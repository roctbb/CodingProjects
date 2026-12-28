<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\DeadlineFeatureCase;

final class ArenaTutorTest extends DeadlineFeatureCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_11_21_230000_create_student_tutor_usage.php'))->up();
        (require database_path('migrations/2026_11_22_003000_add_tutor_budget.php'))->up();
        (require database_path('migrations/2026_11_22_005000_create_ai_token_usage.php'))->up();
        config(['tutor.arena_secret'=>str_repeat('t', 32), 'tutor.guided_only'=>false,
            'ai.providers.openai.key'=>'test', 'ai.providers.openai.base_url'=>'https://tutor.example']);
    }

    private function ask(array $extra = [], int $offset = 0)
    {
        $body = json_encode($extra + ['user_id'=>1, 'request_id'=>(string)Str::uuid(), 'mode'=>'learn',
            'game'=>'sleigh_chase_v1','rules'=>'Правила', 'slot'=>'p2', 'character'=>'elf', 'turn'=>null,
            'question'=>'Почему я на месте?', 'code'=>"x = 1\nprint(x)", 'intent'=>'debug',
            'history'=>[['question'=>'Как читать карту?', 'answer'=>'По столбцам.']]], JSON_UNESCAPED_UNICODE);
        $stamp = (string)(time() + $offset);
        return $this->call('POST', '/api/arena/tutor', [], [], [], [
            'CONTENT_TYPE'=>'application/json', 'HTTP_ACCEPT'=>'application/json','HTTP_X_ARENA_TIME'=>$stamp,
            'HTTP_X_ARENA_SIGNATURE'=>hash_hmac('sha256', $stamp.'.'.$body, str_repeat('t', 32)),
        ], $body);
    }

    private function stub(array $draft, bool $allow = true, ?bool $onTopic = true): void
    {
        Http::fake(function ($request) use ($draft, $allow, $onTopic) {
            $input = json_decode($request['input'], true);
            $this->assertArrayNotHasKey('user_id', $input);
            $this->assertSame('По столбцам.', $input['history'][0]['answer']);
            $reply = $draft;
            if (isset($input['draft'])) {
                $this->assertContains('on_topic', $request['text']['format']['schema']['required']);
                $reply = ['allow'=>$allow, 'reason'=>$allow ? 'ok' : 'strategy'];
                if ($onTopic !== null) $reply['on_topic'] = $onTopic;
            }
            return Http::response(['status'=>'completed',
                'usage'=>['input_tokens'=>100, 'output_tokens'=>32, 'total_tokens'=>132],
                'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>json_encode($reply)]]]]]);
        });
    }

    private function sequence(array ...$steps): void
    {
        $responses = Http::fakeSequence();
        foreach ($steps as $step) {
            $responses->push(['status'=>'completed',
                'usage'=>['input_tokens'=>100, 'output_tokens'=>32, 'total_tokens'=>132],
                'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>json_encode($step)]]]]]);
        }
    }

    private function calls(): array
    {
        return json_decode(DB::table('student_tutor_usage')->value('usage'), true)['calls'];
    }

    public function test_short_exact_student_quotes_reach_the_checker_intact(): void
    {
        $text = "В строке 2 `return 'down'` завершает функцию.";
        $this->stub(['kind'=>'hint','answer'=>$text,'line'=>2]);
        $this->ask(['code'=>"def make_move(*args):\n    return 'down'"])->assertOk()
            ->assertJsonPath('answer',$text)->assertJsonPath('line',2);
        Http::assertSentCount(2);
        $this->assertSame($text, json_decode(Http::recorded()[1][0]['input'],true)['draft']['answer']);
    }

    public function test_modified_quote_is_rewritten_once_and_must_pass_review(): void
    {
        $this->sequence(
            ['answer'=>"Функция выполнила `return 'up'`."],
            ['answer'=>'Проверь, какая ветка сработала.'],
            ['on_topic'=>true, 'allow'=>true, 'reason'=>'ok']
        );
        $this->ask(['code'=>"def make_move(*args):\n    return 'down'"])->assertOk()
            ->assertJsonPath('answer','Проверь, какая ветка сработала.')->assertJsonPath('tokens',396);
        $this->assertSame('quotation', $this->calls()[0]['rejection']);
        Http::assertSentCount(3);
    }

    public function test_reviewer_diagnosis_is_private_and_retry_charges_all_four_calls(): void
    {
        config(['tutor.check_model'=>'checker']);
        $this->sequence(
            ['answer'=>'Ошибка в цикле.'],
            ['on_topic'=>true,'allow'=>false,'reason'=>'diagnosis'],
            ['answer'=>'Проверь индекс.','line'=>2],
            ['on_topic'=>true,'allow'=>true,'reason'=>'ok']
        );
        $reply = $this->ask(['model'=>'gpt-6.1-sol'])->assertOk()
            ->assertJsonPath('answer','Проверь индекс.')->assertJsonPath('tokens',528);
        $this->assertStringNotContainsString('diagnosis', $reply->getContent());
        $calls = $this->calls();
        $this->assertSame('diagnosis', $calls[1]['rejection']);
        $this->assertSame(['gpt-6.1-sol','checker','gpt-6.1-sol','checker'],array_column($calls,'model'));
        $this->assertStringNotContainsString('Ошибка в цикле',json_encode($calls,JSON_UNESCAPED_UNICODE));
        $requests = Http::recorded();
        $this->assertSame($requests[0][0]['input'],$requests[2][0]['input']);
        $this->assertStringContainsString('Перепроверь номер строки',$requests[2][0]['instructions']);
        $this->assertSame($requests[1][0]['instructions'],$requests[3][0]['instructions']);
        $this->assertSame('Проверь индекс.',json_decode($requests[3][0]['input'],true)['draft']['answer']);
        $this->assertDatabaseCount('student_tutor_usage',1);
        $this->assertDatabaseCount('ai_token_usage',4);
    }

    public function test_a_second_rejection_ends_the_question_without_a_third_attempt(): void
    {
        $reject = ['on_topic'=>true,'allow'=>false,'reason'=>'clarity'];
        $this->sequence(['answer'=>'Сложно.'], $reject, ['answer'=>'Очень сложно.'], $reject);
        $this->ask()->assertOk()->assertJsonPath('guided',true)->assertJsonPath('tokens',528);
        $this->assertSame(['clarity','clarity'], array_column($this->calls(),'rejection'));
        Http::assertSentCount(4);
    }

    public function test_a_revision_cannot_spend_past_the_remaining_budget(): void
    {
        Http::fake(function ($request) {
            $step = ['answer'=>'Сложно.'];
            if (isset(json_decode($request['input'],true)['draft'])) {
                config(['tutor.daily_tokens'=>264]);
                $step = ['on_topic'=>true,'allow'=>false,'reason'=>'clarity'];
            }
            return Http::response(['status'=>'completed',
                'usage'=>['input_tokens'=>100, 'output_tokens'=>32, 'total_tokens'=>132],
                'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>json_encode($step)]]]]]);
        });
        $this->ask()->assertOk()->assertJsonPath('guided',true)->assertJsonPath('tokens',264);
        $this->assertSame('clarity', $this->calls()[1]['rejection']);
        $this->assertDatabaseHas('student_tutor_usage',['state'=>'complete','known_tokens'=>264]);
        Http::assertSentCount(2);
    }

    public function test_generated_code_and_links_cannot_be_exempted_as_student_quotes(): void
    {
        $data = ['game'=>'sleigh_chase_v1','code'=>"return 'down'\n# https://example.com"];
        foreach ([
            "return 'down'", "`return 'up'`", "`return 'down'` `return 'down'` `return 'down'`",
            "```return 'down'```", '`https://example.com`', "`def bot(): return 'down'`",
        ] as $text) {
            $this->assertNotNull(\App\Services\Tutor\ArenaAnswerGuard::rejection($text, $data, []));
        }
    }

    public function test_unverified_coordinates_are_replaced_without_inventing_a_map(): void
    {
        $this->sequence(
            ['kind'=>'rules','sources'=>['Блок'],'answer'=>'Эльф в (5, 5), а блок в (6, 6).'],
            ['kind'=>'rules','sources'=>['Блок'],'answer'=>'Блок прикрывает по диагонали.'],
            ['on_topic'=>true,'allow'=>true,'reason'=>'ok']
        );
        $this->ask(['intent'=>'rules','chapters'=>['Блок'=>'Блок прикрывает по диагонали.']])
            ->assertOk()->assertJsonPath('answer','Блок прикрывает по диагонали.');
        $this->assertSame('coordinates', $this->calls()[0]['rejection']);
        Http::assertSentCount(3);
    }

    public function test_documented_coordinates_and_recorded_cells_are_supported(): void
    {
        $text = 'Сравни (2, 9) с (2, 10).';
        $this->stub(['kind'=>'rules','answer'=>$text,'sources'=>['Лёд']]);
        $this->ask(['intent'=>'rules','chapters'=>['Лёд'=>'С (2,10) на (2,9).']])
            ->assertOk()->assertJsonPath('answer',$text);
        $board = array_fill(0,21,str_repeat('.',17));
        $board[2][9] = 'P';
        $this->ask(['intent'=>'chat','chapters'=>['Лёд'=>'Подбор.'],
            'turn'=>['source'=>'local_check','start'=>[2,10],'before'=>$board]])
            ->assertOk()->assertJsonPath('answer',$text);
        Http::assertSentCount(4);
    }

    public function test_only_verbatim_documented_signatures_are_allowed_as_api_references(): void
    {
        $data = ['rules'=>'Определи make_move(x, y, board).', 'chapters'=>['Карта'=>'Вызов `make_move(x, y, board)`.']];
        $signature = '`make_move(x, y, board)`';
        foreach (['Карта', 'API'] as $name) {
            $this->assertNull(\App\Services\Tutor\ArenaAnswerGuard::rejection($signature, $data, [$name]));
        }
        $this->assertNotNull(\App\Services\Tutor\ArenaAnswerGuard::rejection($signature, $data, []));
        foreach (['`make_move(x, y)`', '`make_move(x, y, board): return x`', "def $signature: return 1"] as $body) {
            $this->assertNotNull(\App\Services\Tutor\ArenaAnswerGuard::rejection($body, $data, ['API']));
        }
    }

    public function test_coordinates_come_from_the_supplied_guide_for_any_game(): void
    {
        $data = ['game'=>'new_game', 'chapters'=>['Карта'=>'От (42, 4) сделан сдвиг (-2, 1).']];
        $this->assertNull(\App\Services\Tutor\ArenaAnswerGuard::rejection('Сдвиг (-2, 1) от (42, 4).', $data, ['Карта']));
        $this->assertSame('coordinates', \App\Services\Tutor\ArenaAnswerGuard::rejection('Клетка (9, 3).', $data, ['Карта']));
    }

    public function test_unrecognised_verdict_cannot_grant_approval_or_trigger_retry(): void
    {
        $this->sequence(['answer'=>'Подсказка.'], ['on_topic'=>true,'allow'=>true,'reason'=>'неизвестно']);
        $this->ask()->assertOk()->assertJsonPath('guided',true);
        $this->assertSame('invalid_review',$this->calls()[1]['rejection']);
        Http::assertSentCount(2);
    }

    public function test_both_calls_share_the_student_budget_and_repeated_requests_are_not_charged(): void
    {
        $this->stub(['answer'=>'Сравни две координаты.', 'card'=>'pairs', 'line'=>2]);
        $request = ['request_id'=>(string)Str::uuid()];
        $this->ask($request)->assertOk()->assertJsonPath('guided', false)->assertJsonPath('line', 2)
            ->assertJsonPath('example', fn ($value)=>str_contains($value, 'price'));
        $this->ask($request)->assertStatus(409);
        $this->assertDatabaseCount('ai_token_usage', 2);
        $this->assertDatabaseHas('ai_token_usage', ['user_id'=>1, 'purpose'=>'arena_tutor', 'known_tokens'=>132]);
        $this->assertDatabaseHas('student_tutor_usage',['user_id'=>1,'total_tokens'=>264,'state'=>'complete']);
        Http::assertSentCount(2);
    }

    public function test_provider_failure_keeps_one_reservation_and_allows_a_new_attempt(): void
    {
        config(['tutor.daily_tokens'=>200000]);
        $responses = Http::fakeSequence()->push([], 503);
        foreach ([['answer'=>'Сравни числа.', 'card'=>null, 'line'=>2],
            ['allow'=>true, 'on_topic'=>true, 'reason'=>'ok']] as $step) {
            $responses->push(['status'=>'completed',
                'usage'=>['input_tokens'=>100, 'output_tokens'=>32, 'total_tokens'=>132],
                'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>json_encode($step)]]]]]);
        }
        $first = ['request_id'=>(string)Str::uuid()];
        $this->ask($first)->assertStatus(502);
        $reserve = DB::table('student_tutor_usage')->where('state','unknown')->value('reserved_tokens');
        $this->assertGreaterThan(0, $reserve);
        $this->ask(['operation'=>'limits'])->assertOk()->assertJsonPath('reason', null)
            ->assertJsonPath('daily_tokens_left', 200000 - $reserve);
        $this->ask($first)->assertStatus(409);
        $this->ask()->assertOk()->assertJsonPath('answer', 'Сравни числа.');
        $this->ask(['operation'=>'limits'])->assertJsonPath('daily_tokens_left', 200000 - $reserve - 264);
        config(['tutor.daily_tokens'=>$reserve + 264]);
        $this->ask()->assertStatus(429);
        $this->assertDatabaseCount('student_tutor_usage', 2);
        Http::assertSentCount(3);
    }

    public function test_bad_signature_stale_request_and_missing_student_never_reach_provider(): void
    {
        $this->postJson('/api/arena/tutor', [])->assertForbidden();
        $this->ask([], -120)->assertForbidden();
        $this->ask(['user_id'=>999999])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_checker_rejection_does_not_disclose_a_strategy(): void
    {
        $this->stub(['answer'=>'Сначала атакуй справа.', 'line'=>1, 'card'=>null], false);
        $this->ask()->assertOk()->assertJsonPath('guided', true)->assertJsonPath('line', null)
            ->assertJsonMissing(['answer'=>'Сначала атакуй справа.']);
        Http::assertSentCount(2);
    }

    public function test_off_topic_answer_is_replaced_without_echoing_generated_content(): void
    {
        $this->stub(['kind'=>'off_topic', 'answer'=>'Сторонний ответ', 'line'=>1, 'card'=>'pairs']);
        $this->ask(['intent'=>'chat', 'question'=>'Расскажи о музыке.'])->assertOk()
            ->assertJsonPath('kind', 'off_topic')->assertJsonPath('line', null)
            ->assertJsonPath('example', null)->assertJsonMissing(['answer'=>'Сторонний ответ']);
        Http::assertSentCount(1);
    }

    public function test_checker_must_confirm_topic_even_when_an_answer_is_allowed(): void
    {
        $this->stub(['kind'=>'hint', 'answer'=>'Сторонний ответ'], true, false);
        $this->ask(['intent'=>'chat', 'question'=>'Расскажи о музыке.'])->assertOk()
            ->assertJsonPath('kind', 'off_topic')->assertJsonMissing(['answer'=>'Сторонний ответ']);
        Http::assertSentCount(2);
    }

    public function test_missing_topic_verdict_fails_closed(): void
    {
        $this->stub(['kind'=>'hint', 'answer'=>'Непроверенный ответ'], true, null);
        $this->ask()->assertOk()->assertJsonPath('guided', true)
            ->assertJsonMissing(['answer'=>'Непроверенный ответ']);
    }

    public function test_check_and_program_output_are_data_in_both_stages(): void
    {
        $turn = ['source'=>'local_check', 'start'=>[13,14], 'before'=>array_fill(0,21,str_repeat('.',17)),
            'state'=>['actions'=>['stay','left','right']], 'logs'=>['Вывод из программы'],
            'error'=>['kind'=>'runtime','message'=>'IndexError','line'=>2]];
        $this->stub(['kind'=>'hint','answer'=>'Сверь индекс с длиной списка.', 'line'=>2]);
        $this->ask(['intent'=>'chat','turn'=>$turn, 'code'=>"items = []\nprint(items[2])"])
            ->assertOk()->assertJsonPath('line', 2);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $input = json_decode($request['input'], true);
            $this->assertSame($turn, $input['turn']);
            $this->assertSame("items = []\nprint(items[2])", $input['code']);
            $this->assertStringNotContainsString('Вывод из программы', $request['instructions']);
            $this->assertStringContainsString('local_check', $request['instructions']);
        }
    }

    public function test_sleigh_check_preserves_python_mappings_in_both_model_inputs(): void
    {
        $this->stub(['kind'=>'snippet', 'answer'=>'Это словарь. Так можно проверить наличие буквы.',
            'snippet'=>'hidden = "E" in state["covered"]']);
        foreach ([(object) [], ['left'=>[12,12]]] as $moves) {
            $turn = ['source'=>'local_check', 'state'=>['covered'=>(object) [], 'moves'=>$moves,
                'actions'=>['stay'], 'frozen'=>[]], 'logs'=>[]];
            $this->ask(['intent'=>'chat', 'turn'=>$turn, 'question'=>'Как проверить наличие буквы?'])
                ->assertOk()->assertJsonPath('kind','snippet');
        }
        Http::assertSentCount(4);
        foreach (Http::recorded() as $i => [$request]) {
            $turn = json_decode($request['input'])->turn;
            $this->assertIsObject($turn->state->covered);
            $this->assertIsObject($turn->state->moves);
            $this->assertSame($i < 2 ? [] : ['left'=>[12,12]], (array) $turn->state->moves);
            $this->assertSame([], $turn->state->frozen);
            $this->assertSame([], $turn->logs);
        }
    }

    public function test_code_and_unapproved_examples_are_blocked_before_review(): void
    {
        $this->stub(['answer'=>'def make_move(x): return x', 'line'=>1, 'card'=>'custom']);
        $this->ask()->assertOk()->assertJsonPath('guided', true)->assertJsonPath('example', null);
        Http::assertSentCount(1);
    }

    public function test_free_chat_preserves_the_editor_context_and_validates_the_response_schema(): void
    {
        Http::fake(function ($request) {
            $input = json_decode($request['input'], true);
            $this->assertSame("x = 1\nprint(x)", $input['code']);
            $this->assertSame([2,2], $input['turn']['focus_lines']);
            $this->assertSame('Хочу проверить число', $input['goal']);
            $reply = ['on_topic'=>true, 'allow'=>true, 'reason'=>'ok'];
            if (!isset($input['draft'])) {
                $schema = $request['text']['format']['schema'];
                $this->assertContains('rules', $schema['properties']['kind']['enum']);
                $this->assertContains('off_topic', $schema['properties']['kind']['enum']);
                $this->assertContains('Погода', $schema['properties']['sources']['items']['enum']);
                $this->assertContains('goal', $schema['required']);
                $this->assertSame([null], $schema['properties']['card']['enum']);
                $reply = ['answer'=>'Какое число ты видишь?', 'line'=>2, 'kind'=>'hint',
                    'sources'=>[], 'card'=>null, 'goal'=>'Вымышленная цель'];
            }
            return Http::response(['usage'=>['input_tokens'=>10, 'output_tokens'=>2, 'total_tokens'=>12],
                'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>json_encode($reply)]]]]]);
        });
        $this->ask(['intent'=>'chat', 'goal'=>'Хочу проверить число', 'turn'=>['focus_lines'=>[2,2]],
            'chapters'=>['Погода'=>'Ветер меняет шаг.']])
            ->assertOk()->assertJsonPath('line', 2)->assertJsonPath('goal', null);
    }

    public function test_rules_can_be_detailed_but_cannot_cite_nonexistent_sections(): void
    {
        $text = str_repeat('При порыве эльф не идёт против ветра. ', 38);
        $this->stub(['answer'=>$text, 'kind'=>'rules', 'card'=>null, 'line'=>null, 'sources'=>['Погода']]);
        $this->ask(['intent'=>'chat','chapters'=>['Погода'=>'Ветер меняет шаг.']])
            ->assertOk()->assertJsonPath('answer',trim($text))->assertJsonPath('sources.0','Погода');
        $this->ask(['intent'=>'chat','chapters'=>['Счёт'=>'Подбор даёт одно очко.']])
            ->assertOk()->assertJsonPath('guided',true);
        Http::assertSentCount(4);
    }

    public function test_status_is_free_and_the_shared_daily_allowance_is_enforced(): void
    {
        config(['tutor.daily_tokens'=>200000]);
        $this->stub(['answer'=>'Сравни числа.', 'kind'=>'hint', 'card'=>null, 'line'=>2]);
        $this->ask(['operation'=>'limits'])->assertOk()->assertJsonPath('daily_tokens_left',200000);
        $this->ask(['intent'=>'chat'])->assertOk();
        $this->ask(['operation'=>'limits'])->assertOk()->assertJsonPath('daily_tokens_left',199736);
        config(['tutor.daily_tokens'=>264]);
        $this->ask(['operation'=>'limits'])->assertOk()->assertJsonPath('daily_tokens_left',0);
        $this->ask(['intent'=>'chat'])->assertStatus(429);
        $this->assertDatabaseCount('student_tutor_usage',1);
        Http::assertSentCount(2);
    }

    public function test_more_than_fifteen_questions_share_only_the_token_budget(): void
    {
        $this->stub(['answer'=>'Сравни числа.', 'kind'=>'hint', 'card'=>null, 'line'=>2]);
        config(['tutor.daily_tokens'=>1600000]);
        for ($i=0; $i<16; $i++) $this->ask(['intent'=>'chat'])->assertOk();
        $this->assertDatabaseCount('student_tutor_usage',16);
        $this->ask(['operation'=>'limits'])->assertJsonPath('daily_tokens_left',1600000-16*264);
    }

    public function test_first_question_can_receive_one_reviewed_fragment_and_explanation(): void
    {
        $code = "coins = []\nfor col in range(x + 1, len(board)):\n    if board[col][y] == 1:\n        coins.append(col)";
        $text = 'Меняется номер столбца. Строка остаётся той же.';
        $this->stub(['kind'=>'snippet', 'snippet'=>$code, 'answer'=>$text, 'card'=>null, 'line'=>null]);
        $this->ask(['intent'=>'chat','game'=>'coins_right_down_v1','question'=>'Как найти монеты справа?'])
            ->assertOk()->assertJsonPath('guided', false)->assertJsonPath('answer',$text)
            ->assertJsonPath('example',$code);
        Http::assertSentCount(2);
        $schema = Http::recorded()[0][0]['text']['format']['schema'];
        $this->assertContains('snippet', $schema['properties']['kind']['enum']);
        $this->assertSame($code, json_decode(Http::recorded()[1][0]['input'],true)['draft']['snippet']);
    }

    public function test_twenty_lines_are_allowed_but_more_are_not_disclosed(): void
    {
        $lines = array_fill(0,20,'seen.add(node)');
        $code = implode("\n",$lines);
        $snippet = ['kind'=>'snippet','answer'=>'Сохраняем посещённые вершины.'];
        $this->sequence(
            $snippet + ['snippet'=>$code], ['on_topic'=>true,'allow'=>true,'reason'=>'ok'],
            $snippet + ['snippet'=>$code."\npass"],
            $snippet + ['snippet'=>implode("\r", $lines)."\rpass"],
            $snippet + ['snippet'=>str_repeat('x',1601)]
        );
        $this->ask(['intent'=>'idea'])->assertOk()->assertJsonPath('example',$code);
        for ($i=0; $i<3; $i++) {
            $this->ask(['intent'=>'idea'])->assertOk()->assertJsonPath('example',null)->assertJsonPath('guided',true);
        }
        Http::assertSentCount(5);
    }

    public function test_fragments_cannot_override_modes_or_supply_a_bot(): void
    {
        $snippet = ['kind'=>'snippet','snippet'=>'seen.add(node)','answer'=>'Запоминаем клетки.'];
        $this->sequence($snippet, $snippet, $snippet, $snippet,
            ['card'=>'set'] + $snippet,
            ['snippet'=>"def make_move(x, y, board):\n    return 'right'"] + $snippet,
            ['kind'=>'hint'] + $snippet,
            ['snippet'=>'a=1; b=2'] + $snippet);
        foreach ([
            ['mode'=>'reference'], ['mode'=>'debug'], ['intent'=>'rules','chapters'=>['Поле'=>'Описание поля']], ['intent'=>'turn'],
            ['intent'=>'idea'], [], [], [],
        ] as $case) {
            $this->ask($case + ['intent'=>'chat'])->assertOk()->assertJsonPath('guided',true)
                ->assertJsonPath('example',null);
        }
        Http::assertSentCount(8);
    }

    public function test_review_of_a_continuation_includes_prior_fragments_and_can_stop_assembly(): void
    {
        $prior = [
            ['same_chat'=>false, 'question'=>'Как хранить точки?', 'example'=>'points = []', 'kind'=>'snippet'],
            ['same_chat'=>true, 'question'=>'Как добавить точку?', 'example'=>'points.append(pos)', 'kind'=>'snippet'],
        ];
        $this->sequence(
            ['kind'=>'snippet', 'snippet'=>'choice = plan(points)', 'answer'=>'Собери всё вместе.'],
            ['on_topic'=>true, 'allow'=>false, 'reason'=>'solution']
        );
        $response = $this->ask(['intent'=>'chat','history'=>$prior,'question'=>'А теперь закончи за меня.']);
        $response->assertOk()->assertJsonPath('guided',true)->assertJsonPath('example',null);
        $this->assertStringNotContainsString('plan(points)', $response->getContent());
        $review = json_decode(Http::recorded()[1][0]['input'], true);
        $this->assertSame($prior, $review['history']);
        $this->assertSame('solution', $this->calls()[1]['rejection']);
        Http::assertSentCount(2);
    }

    public function test_rejected_snippet_is_never_returned(): void
    {
        $this->stub(['kind'=>'snippet','snippet'=>'best = max(scores)','answer'=>'Выбери максимальный счёт.'], false);
        $this->ask(['intent'=>'chat'])->assertOk()->assertJsonPath('example',null)->assertJsonPath('guided',true);
        Http::assertSentCount(2);
    }

    public function test_example_requires_a_prior_explanation_in_this_chat(): void
    {
        $this->stub(['answer'=>'Посмотри на множество.', 'kind'=>'example', 'card'=>'set', 'line'=>null]);
        $this->ask(['intent'=>'chat'])->assertOk()->assertJsonPath('guided',true);
        $this->ask(['intent'=>'chat','history'=>[['same_chat'=>true,'kind'=>'explain','answer'=>'По столбцам.']]])
            ->assertOk()->assertJsonPath('guided',false)->assertJsonPath('example',fn ($text)=>str_contains($text,'Тула'));
        Http::assertSentCount(3);
    }

    public function test_chat_without_code_in_reference_mode(): void
    {
        $this->stub(['answer'=>'Проверь строку.', 'kind'=>'hint', 'card'=>null, 'line'=>2]);
        $this->ask(['intent'=>'chat','mode'=>'reference'])->assertOk()->assertJsonPath('guided',true);
        Http::assertSentCount(1);
    }

    public function test_signed_arena_model_applies_only_to_generation_and_charges_both_stages(): void
    {
        config(['tutor.model'=>'standard', 'tutor.check_model'=>'checker',
            'tutor.arena_rates'=>['gpt-6.1-sol'=>['input'=>2,'output'=>4], 'checker'=>['input'=>1,'output'=>2]]]);
        $this->stub(['answer'=>'Сравни две координаты.', 'line'=>2]);
        $this->ask(['model'=>'unlisted'])->assertUnprocessable();
        $this->ask(['model'=>'gpt-6.1-sol'])->assertOk()->assertJsonPath('model','gpt-6.1-sol')
            ->assertJsonPath('tokens',264)->assertJsonPath('cost_usd',0.000492);
        $this->ask()->assertOk()->assertJsonPath('model','standard')->assertJsonPath('cost_usd',null);
        $this->assertSame(['gpt-6.1-sol','checker','standard','checker'],
            Http::recorded()->map(function ($pair) {
                $this->assertArrayNotHasKey('model', json_decode($pair[0]['input'],true));
                return $pair[0]['model'];
            })->all());
    }

    public function test_cache_only_reuses_verified_public_rules_with_identical_context(): void
    {
        Http::fake(function ($request) {
            $input = json_decode($request['input'], true);
            $reply = isset($input['draft']) ? ['on_topic'=>true,'allow'=>true,'reason'=>'ok'] : ['kind'=>'rules','answer'=>'**Порыв** меняет шаг.', 'sources'=>['Погода']];
            return Http::response(['usage'=>['input_tokens'=>10, 'output_tokens'=>2, 'total_tokens'=>12],
                'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>json_encode($reply)]]]]]);
        });
        $base = ['intent'=>'chat','code'=>null,'question'=>'Как работает ветер?', 'history'=>[], 'chapters'=>['Погода'=>'Ветер меняет шаг.']];
        $this->ask($base)->assertOk()->assertJsonPath('cached',false);
        $this->ask($base)->assertOk()->assertJsonPath('cached',true)->assertJsonPath('tokens',0);
        $this->ask(['chapters'=>['Погода'=>'Новые правила.']] + $base)->assertOk()->assertJsonPath('cached',false);
        $this->ask(['code'=>'print(1)'] + $base)->assertOk()->assertJsonPath('cached',false);
        $this->ask(['history'=>[['question'=>'А вчера?']]] + $base)->assertOk()->assertJsonPath('cached',false);
        Http::assertSentCount(8);
    }
}
