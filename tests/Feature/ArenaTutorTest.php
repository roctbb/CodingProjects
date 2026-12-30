<?php

namespace Tests\Feature;

use App\Services\Tutor\ArenaAnswerGuard;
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

    public function test_draft_comparison_reaches_both_models_and_the_existing_revision(): void
    {
        $this->sequence(
            ['kind'=>'explain','answer'=>'Я ошибся, переменная уже была определена.'],
            ['on_topic'=>true,'allow'=>false,'reason'=>'diagnosis'],
            ['kind'=>'explain','answer'=>'Сейчас переменная определена до вызова.'],
            ['on_topic'=>true,'allow'=>true,'reason'=>'ok']
        );
        $history = [['same_chat'=>true, 'slot'=>'p2', 'character'=>'elf', 'draft_relation'=>'changed',
            'prior_inspection'=>['line'=>1, 'reason'=>'undefined'],
            'question'=>'Почему ошибка?', 'answer'=>'Переменная не определена.']];
        $this->ask(['intent'=>'chat', 'question'=>'а сейчас?', 'turn'=>['source'=>'draft'], 'history'=>$history])
            ->assertOk()->assertJsonPath('answer', 'Сейчас переменная определена до вызова.')
            ->assertJsonMissingPath('draft_relation');
        Http::assertSentCount(4);
        foreach (Http::recorded() as [$request]) {
            $input = json_decode($request['input'], true);
            $this->assertSame($history, $input['history']);
            foreach (['draft_relation', 'same_tree', 'changed', 'prior_inspection', 'unchanged_through'] as $term) {
                $this->assertStringContainsString($term, $request['instructions']);
            }
            if (isset($input['draft'])) {
                $this->assertStringContainsString('diagnosis', $request['instructions']);
            }
        }
        $this->assertSame('diagnosis', $this->calls()[1]['rejection']);
    }

    public function test_old_turn_without_comparison_is_not_treated_as_unchanged(): void
    {
        $this->sequence(['kind'=>'hint','answer'=>'Проверь значение переменной.'],
            ['on_topic'=>true,'allow'=>true,'reason'=>'ok']);
        $previous = ['same_chat'=>true, 'slot'=>'p2', 'character'=>'elf',
            'question'=>'Какая ошибка?', 'answer'=>'Проверь отступ.'];
        $this->ask(['intent'=>'chat', 'turn'=>['source'=>'local_check'], 'history'=>[$previous]])->assertOk();
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringContainsString('draft_relation', $request['instructions']);
            $this->assertSame([$previous], json_decode($request['input'], true)['history']);
        }
    }

    public function test_no_comparison_prompt_without_both_current_and_relevant_prior_context(): void
    {
        $row = ['same_chat'=>true, 'slot'=>'p2', 'character'=>'elf', 'question'=>'Как?', 'answer'=>'Проверь.'];
        $base = ['intent'=>'chat', 'turn'=>['source'=>'draft'], 'history'=>[$row]];
        $cases = [
            ['history'=>[]], ['code'=>null], ['turn'=>['source'=>'snapshot']],
            ['history'=>[['same_chat'=>false] + $row]], ['history'=>[['slot'=>'p1'] + $row]],
            ['history'=>[['character'=>'deer'] + $row]],
        ];
        $steps = [];
        foreach ($cases as $_) {
            $steps[] = ['kind'=>'hint','answer'=>'Проверь значение переменной.'];
            $steps[] = ['on_topic'=>true,'allow'=>true,'reason'=>'ok'];
        }
        $this->sequence(...$steps);
        foreach ($cases as $case) $this->ask($case + $base)->assertOk();
        Http::assertSentCount(2 * count($cases));
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString('draft_relation', $request['instructions']);
        }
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

    public function test_the_same_hypothetical_positions_reach_both_model_calls(): void
    {
        $text = 'По твоему условию из (1, 1) в (2, 2) пройти нельзя. Стена в (1, 2) закрывает угол.';
        $this->stub(['kind'=>'rules', 'answer'=>$text, 'sources'=>['Поле']]);
        $this->ask(['intent'=>'rules', 'chapters'=>['Поле'=>'Стена сбоку закрывает угол.'],
            'question'=>'На клетке 1, 1. Хочу на клетку 2,2. В 2 1 пусто. В клетке 1, 2 стена. Можно?'])
            ->assertOk()->assertJsonPath('answer', $text);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $input = json_decode($request['input'], true);
            $this->assertSame([[1, 1], [2, 2], [2, 1], [1, 2]], $input['question_points']);
            $this->assertSame(!isset($input['draft']), str_contains($request['instructions'], 'виды преград'));
        }
    }

    public function test_question_cells_are_ordered_pairs_never_independent_axes_or_replay_evidence(): void
    {
        $data = ['question'=>"Герой в 16 19\nДерево в 16 16\nВраг в 15 12. Попаду?", 'turn'=>['source'=>'draft']];
        $this->assertSame([[16, 19], [16, 16], [15, 12]], ArenaAnswerGuard::questionPoints($data));
        $this->assertNull(ArenaAnswerGuard::rejection('Если герой стоит в (16,19), цель в (15, 12) смещена.', $data, []));
        foreach (['В (19, 16).', 'На клетке 15,19.', 'Цель в 16 12.', 'В (999999999999999, 19).'] as $text) {
            $this->assertSame('coordinates', ArenaAnswerGuard::rejection($text, $data, []));
        }
        $draft = ['answer'=>'Преграда в (4, 7). При проверке броска учитывай препятствия на его пути.'];
        $this->assertNull(ArenaAnswerGuard::withoutUnsupportedSentence($draft, $data, 'coordinates'));
        foreach (['local_check', 'snapshot', 'draft'] as $source) {
            $data['turn'] = ['source'=>$source, 'start'=>[3, 5]];
            $this->assertSame([], ArenaAnswerGuard::questionPoints($data));
            $this->assertSame('coordinates', ArenaAnswerGuard::rejection('Цель в (15,12).', $data, []));
            $this->assertNull(ArenaAnswerGuard::rejection('Старт в (3,5).', $data, []));
        }
    }

    public function test_cells_are_bounded_and_distinct_from_counts_and_literal_indices(): void
    {
        $q = "От (-1, 3) к [4;2], x=4 y=2. Точка:5,6. В 2, 3 хода?\n"
            ."# (8, 8)\nreturn (7, 7)\n\x60\x60\x60python\np = (9, 9)\n\x60\x60\x60\nfield[10][17]";
        $data = ['question'=>$q, 'code'=>'print(field[10][17])'];
        $this->assertSame([[-1, 3], [4, 2], [5, 6]], ArenaAnswerGuard::questionPoints($data));
        $this->assertCount(12, ArenaAnswerGuard::questionPoints(['question'=>implode(' ',
            array_map(fn ($x) => "($x, 0)", range(0, 20)))]));
        $this->assertNull(ArenaAnswerGuard::rejection('Проверь индекс в `field[10][17]`.', $data, []));
        foreach (['Позиция (10, 17).', 'Индекс `field[17][10]`.', 'Индекс `ield[10][17]`.'] as $text) {
            $this->assertSame('coordinates', ArenaAnswerGuard::rejection($text, $data, []));
        }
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
            ...array_fill(0, 2, $snippet + ['snippet'=>$code."\npass"]),
            ...array_fill(0, 2, $snippet + ['snippet'=>implode("\r", $lines)."\rpass"]),
            ...array_fill(0, 2, $snippet + ['snippet'=>str_repeat('x',1601)])
        );
        $this->ask(['intent'=>'idea'])->assertOk()->assertJsonPath('example',$code);
        for ($i=0; $i<3; $i++) {
            $this->ask(['intent'=>'idea'])->assertOk()->assertJsonPath('example',null)->assertJsonPath('guided',true);
        }
        Http::assertSentCount(8);
    }

    public function test_fragments_cannot_override_modes_or_supply_a_bot(): void
    {
        $snippet = ['kind'=>'snippet','snippet'=>'seen.add(node)','answer'=>'Запоминаем клетки.'];
        $this->sequence($snippet, $snippet, $snippet, $snippet,
            ['card'=>'set'] + $snippet,
            ['snippet'=>"def make_move(x, y, board):\n    return 'right'"] + $snippet,
            ['kind'=>'hint'] + $snippet,
            ['snippet'=>'a=1; b=2'] + $snippet, ['snippet'=>'a=1; b=2'] + $snippet);
        foreach ([
            ['mode'=>'reference'], ['mode'=>'debug'], ['intent'=>'rules','chapters'=>['Поле'=>'Описание поля']], ['intent'=>'turn'],
            ['intent'=>'idea'], [], [], [],
        ] as $case) {
            $this->ask($case + ['intent'=>'chat'])->assertOk()->assertJsonPath('guided',true)
                ->assertJsonPath('example',null);
        }
        Http::assertSentCount(9);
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
        $this->ask(['intent'=>'chat'])->assertOk()->assertJsonPath('example',null)->assertJsonPath('guided',true)
            ->assertJsonMissing(['answer'=>'Выбери максимальный счёт.'])
            ->assertJsonFragment(['answer'=>'Я могу написать ветку по твоему правилу. При каком условии герой должен выполнить выбранное тобой действие?']);
        Http::assertSentCount(4);
    }

    public function test_student_chosen_branch_can_be_rewritten_and_must_pass_fresh_review(): void
    {
        $branch = "    if \"repair 1\" in state[\"actions\"]:\n        return \"repair 1\"";
        $this->sequence(
            ['kind'=>'snippet','snippet'=>'return "collect"','answer'=>'Сначала накопи снег.'],
            ['on_topic'=>true,'allow'=>false,'reason'=>'strategy'],
            ['kind'=>'snippet','snippet'=>$branch,'answer'=>'Замени условие в строке 2.', 'line'=>2],
            ['on_topic'=>true,'allow'=>true,'reason'=>'ok']
        );
        $this->ask(['intent'=>'chat', 'character'=>'snowman',
            'question'=>'Хочу чинить первый блок, как только ремонт доступен. Напиши условие.',
            'code'=>"def make_move(x, y, field, state):\n    if health == 1:\n        return 'repair 1'\n    return 'stay'"])
            ->assertOk()->assertJsonPath('example',$branch)->assertJsonPath('line',2)
            ->assertJsonPath('tokens',528)->assertJsonPath('guided',false);
        $requests = Http::recorded();
        $this->assertSame($requests[0][0]['input'], $requests[2][0]['input']);
        $this->assertStringNotContainsString('накопи снег', $requests[2][0]['instructions']);
        $this->assertSame($branch, json_decode($requests[3][0]['input'], true)['draft']['snippet']);
        $usage = json_decode(DB::table('student_tutor_usage')->value('usage'), true);
        $this->assertTrue($usage['retried']);
        $this->assertNull($usage['final_rejection']);
        $this->assertSame(64, strlen($usage['prompt_version']));
        $this->assertSame('strategy', $usage['calls'][1]['rejection']);
        Http::assertSentCount(4);
    }

    public function test_invalid_format_can_be_replaced_with_a_complete_checked_helper(): void
    {
        $code = "def closest(points, x, y):\n    if not points:\n        return None\n    return min(points, key=lambda p: abs(p[0]-x) + abs(p[1]-y))";
        $this->sequence(
            ['kind'=>'snippet','snippet'=>'x=1; y=2','answer'=>'Сбой формата.'],
            ['kind'=>'snippet','snippet'=>$code,'answer'=>'Функция возвращает ближайшую точку или None.'],
            ['on_topic'=>true,'allow'=>true,'reason'=>'ok']
        );
        $this->ask(['intent'=>'idea','question'=>'Напиши функцию поиска ближайшей точки по манхэттенскому расстоянию.'])
            ->assertOk()->assertJsonPath('example', $code)->assertJsonPath('tokens',396);
        $this->assertSame('format', $this->calls()[0]['rejection']);
        Http::assertSentCount(3);
    }

    public function test_failed_diagnosis_reuses_only_confirmed_line_and_varies_repeated_hint(): void
    {
        $draft = ['answer'=>'Непроверенное объяснение.'];
        $reject = ['on_topic'=>true, 'allow'=>false, 'reason'=>'diagnosis'];
        $this->sequence($draft, $reject, $draft, $reject, $draft, $reject, $draft, $reject);
        $data = ['intent'=>'chat', 'turn'=>['source'=>'local_check',
            'error'=>['line'=>2, 'message'=>'Детали ошибки'], 'logs'=>['Содержимое журнала']]];
        $first = $this->ask($data)->assertOk()->assertJsonPath('guided',true)->json('answer');
        $this->assertStringContainsString('строку 2', $first);
        $this->assertStringNotContainsString('Непроверенное', $first);
        $this->assertStringNotContainsString('Детали ошибки', $first);
        $this->assertStringNotContainsString('Содержимое журнала', $first);
        $data['history'] = [['question'=>'Почему я на месте?', 'answer'=>$first, 'same_chat'=>true,
            'character'=>'elf', 'slot'=>'p2']];
        $next = $this->ask($data)->assertOk()->assertJsonPath('guided',true)->json('answer');
        $this->assertNotSame($first, $next);
        Http::assertSentCount(8);
    }

    public function test_partial_json_is_never_shown_or_automatically_rebilled(): void
    {
        Http::fakeSequence()->push(['status'=>'completed',
            'usage'=>['input_tokens'=>100,'output_tokens'=>1200,'total_tokens'=>1300],
            'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>'{"answer":"черновик']]]]]);
        $this->ask(['intent'=>'chat'])->assertStatus(502)->assertJsonPath('message','arena_tutor_incomplete');
        $this->assertSame('incomplete',$this->calls()[0]['rejection']);
        Http::assertSentCount(1);
    }

    public function test_only_requested_algorithm_code_has_extra_generation_room(): void
    {
        $this->stub(['kind'=>'hint','answer'=>'Проверь, как отмечены посещённые вершины.']);
        $questions = [
            ['Напиши функцию BFS с параметром diag.', 1600],
            ['Хочу сделать алгоритм поиска пути для своего героя.', 1600],
            ['Дай BFS.', 1600],
            ['Нужна функция DFS.', 1600],
            ['Хочу понять алгоритм BFS.', 1200],
            ['Какой алгоритм нужен для поиска пути?', 1200],
            ['Дай подсказку по алгоритму BFS.', 1200],
            ['Покажи, как работает алгоритм BFS.', 1200],
            ['Объясни без кода, как работает BFS.', 1200],
            ['Покажи алгоритм поиска пути, только логику.', 1200],
            ['Напиши проверку правого края карты.', 1200],
            ['Какой алгоритм мне использовать?', 1200],
        ];
        foreach ($questions as $i => [$q, $size]) {
            $this->ask(['intent'=>'chat','question'=>$q])->assertOk();
            $first = Http::recorded()[2 * $i][0];
            $second = Http::recorded()[2 * $i + 1][0];
            $this->assertSame($size, $first['max_output_tokens']);
            $this->assertSame(1200, $second['max_output_tokens']);
            $this->assertSame($size > 1200, str_contains($first['instructions'], 'одну самостоятельную функцию'));
        }
    }

    public function test_rules_format_repair_keeps_the_restricted_schema_and_cited_sources(): void
    {
        $text = 'Ключом служит пара координат клетки. Если записи нет, на ней нет маяка.';
        $this->sequence(
            ['kind'=>'rules', 'answer'=>'Неудачное описание поля.', 'sources'=>['Карта']],
            ['allow'=>false,'on_topic'=>true,'reason'=>'format'],
            ['kind'=>'rules', 'answer'=>$text, 'sources'=>['Карта']],
            ['allow'=>true,'on_topic'=>true,'reason'=>'ok']
        );
        $this->ask(['intent'=>'rules','question'=>'Как найти маяк?', 'chapters'=>['Карта'=>$text]])
            ->assertOk()->assertJsonPath('answer',$text)->assertJsonPath('tokens',528);
        Http::assertSentCount(4);
        $next = Http::recorded()[2][0];
        $this->assertSame(Http::recorded()[0][0]['input'], $next['input']);
        $this->assertSame(Http::recorded()[0][0]['text'], $next['text']);
        $this->assertStringContainsString('обычными словами', $next['instructions']);
        $this->assertStringNotContainsString('Неудачное описание поля', $next['input']);
        $this->assertSame([null], $next['text']['format']['schema']['properties']['snippet']['enum']);
        $this->assertSame('format', $this->calls()[1]['rejection']);
    }

    public function test_rules_do_not_get_a_code_retry_on_a_local_format_failure(): void
    {
        $this->sequence(['kind'=>'rules', 'answer'=>'', 'sources'=>['Карта']]);
        $this->ask(['intent'=>'rules','question'=>'Как найти маяк?', 'chapters'=>['Карта'=>'Маяк на карте.']])
            ->assertOk()->assertJsonPath('guided',true);
        Http::assertSentCount(1);
    }

    private function cappedResponse(int $limit = 1200): array
    {
        return ['status'=>'incomplete', 'incomplete_details'=>['reason'=>'max_output_tokens'],
            'usage'=>['input_tokens'=>100, 'output_tokens'=>$limit, 'total_tokens'=>100 + $limit],
            'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>'{"answer":"discarded']]]]];
    }

    public function test_confirmed_generation_limit_uses_one_fresh_smaller_attempt_and_a_review(): void
    {
        $code = "def inside(x, y, width, height):\n    return 0 <= x < width and 0 <= y < height";
        $complete = fn ($draft) => ['status'=>'completed',
            'usage'=>['input_tokens'=>100, 'output_tokens'=>32, 'total_tokens'=>132],
            'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>json_encode($draft)]]]]];
        Http::fakeSequence()->push($this->cappedResponse())
            ->push($complete(['kind'=>'snippet', 'snippet'=>$code, 'answer'=>'Это проверка границы для одного шага.']))
            ->push($complete(['allow'=>true, 'on_topic'=>true, 'reason'=>'ok']));
        $this->ask(['intent'=>'chat','question'=>'Напиши функцию обхода с проверкой границ.'])
            ->assertOk()->assertJsonPath('example', $code)->assertJsonPath('tokens', 1564)->assertJsonPath('guided', false);
        $calls = $this->calls();
        $this->assertSame(['answer','answer','check'], array_column($calls, 'stage'));
        $this->assertSame('incomplete', $calls[0]['rejection']);
        $this->assertStringContainsString('до 10 строк', Http::recorded()[1][0]['instructions']);
        foreach (Http::recorded() as [$request]) {
            $this->assertSame(1200, $request['max_output_tokens']);
            $this->assertStringNotContainsString('discarded', $request->body());
        }
        $this->assertSame($code, json_decode(Http::recorded()[2][0]['input'], true)['draft']['snippet']);
    }

    public function test_second_generation_limit_returns_a_safe_prompt_without_a_third_attempt(): void
    {
        Http::fakeSequence()->push($this->cappedResponse(1600))->push($this->cappedResponse(1600));
        $response = $this->ask(['intent'=>'idea', 'question'=>'Дай код для поиска пути.'])
            ->assertOk()->assertJsonPath('guided', true)->assertJsonPath('tokens', 3400);
        $this->assertStringContainsString('Фрагмент не поместился', $response->json('answer'));
        $this->assertStringNotContainsString('discarded', $response->getContent());
        Http::assertSentCount(2);
    }

    public function test_retry_is_not_available_for_hints_diagnostics_or_unconfirmed_limits(): void
    {
        $cap = $this->cappedResponse();
        $call = ['intent'=>'chat', 'question'=>'Напиши код для одного перехода.'];
        $requests = [
            [$cap, ['intent'=>'chat', 'question'=>'Дай подсказку без кода про функцию.']],
            [$cap, ['intent'=>'chat', 'question'=>'Хочу понять алгоритм BFS.']],
            [$cap, ['intent'=>'chat', 'question'=>'Дай подсказку по алгоритму BFS.']],
            [$cap, ['intent'=>'chat', 'question'=>'Объясни, что делает эта функция.']],
            [$cap, ['intent'=>'debug', 'question'=>'Исправь код.']],
            [$cap, ['turn'=>['source'=>'local_check', 'action'=>'explain']] + $call],
            [array_replace($cap, ['incomplete_details'=>['reason'=>'other']]), $call],
            [array_replace($cap, ['usage'=>['output_tokens'=>1200]]), $call],
            [array_replace($cap, ['usage'=>['input_tokens'=>50, 'output_tokens'=>100]]), $call],
            [array_replace($cap, ['status'=>'completed']), $call],
        ];
        $sequence = Http::fakeSequence();
        foreach ($requests as [$response]) $sequence->push($response);
        foreach ($requests as $i => [, $payload]) {
            $this->ask($payload)->assertStatus(502);
            Http::assertSentCount($i + 1);
        }
    }

    public function test_checker_limit_never_creates_a_second_generation(): void
    {
        Http::fakeSequence()->push(['status'=>'completed',
            'usage'=>['input_tokens'=>100, 'output_tokens'=>32, 'total_tokens'=>132],
            'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>'{"answer":"Проверь границу."}']]]]])
            ->push($this->cappedResponse());
        $this->ask(['intent'=>'chat', 'question'=>'Напиши код для одного перехода.'])->assertStatus(502);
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

    public function test_game_controls_do_not_enter_either_prompt_and_reject_custom_entrypoint(): void
    {
        $extra = ['intent'=>'chat', 'game'=>'harbor_v2', 'controls'=>[
            'entrypoints'=>['bid'], 'steps_field'=>'paths', 'public_faq'=>false,
        ], 'turn'=>['source'=>'local_check', 'state'=>['paths'=>['east'=>[1,2]],'positions'=>(object)[], 'tags'=>[]]]];
        $this->sequence(
            ['kind'=>'snippet','answer'=>'Готово.','snippet'=>'def bid(n): return 3'],
            ['kind'=>'hint','answer'=>'Проверь шаг в (1, 2).'],
            ['allow'=>true, 'on_topic'=>true, 'reason'=>'ok']
        );
        $this->ask($extra)->assertOk()->assertJsonPath('example',null)->assertJsonPath('guided',true);
        $this->ask($extra)->assertOk()->assertJsonPath('answer','Проверь шаг в (1, 2).');
        Http::assertSentCount(3);
        foreach (Http::recorded() as [$request]) {
            $input = json_decode($request['input']);
            $this->assertFalse(property_exists($input, 'controls'));
            $this->assertInstanceOf(\stdClass::class, $input->turn->state->positions);
            $this->assertSame([], $input->turn->state->tags);
        }
        $this->ask(['controls'=>['entrypoints'=>['not(a.name)']]])->assertStatus(422);
    }

    public function test_package_controls_apply_to_prose_and_multibyte_map_symbols(): void
    {
        $data = ['controls'=>['entrypoints'=>['bid'], 'empty_cell'=>'_'], 'rules'=>'Вызов bid(n).',
            'turn'=>['source'=>'local_check', 'before'=>['⚓_']]];
        $this->assertNull(ArenaAnswerGuard::rejection('Источник `bid(n)`.', $data, ['API']));
        $this->assertSame('solution', ArenaAnswerGuard::rejection('Вызови bid(12).', $data, []));
        $this->assertSame('solution', ArenaAnswerGuard::snippetRejection('bid = lambda n: 12', $data));
        $this->assertNull(ArenaAnswerGuard::snippetRejection('return bid + 1', $data));
        $this->assertSame('solution', ArenaAnswerGuard::snippetRejection('return make_move'));
        $this->assertNull(ArenaAnswerGuard::rejection('Якорь в (0, 0).', $data, []));
        $this->assertSame('coordinates', ArenaAnswerGuard::rejection('Якорь в (0, 1).', $data, []));
        $this->assertSame('coordinates', ArenaAnswerGuard::rejection('Якорь в (0, 2).', $data, []));
    }

    public function test_wrong_line_in_automatic_review_is_repaired_once_before_review(): void
    {
        $this->sequence(
            ['answer'=>'Ошибку ищи в начале.', 'line'=>1],
            ['answer'=>'Проверь имя во второй строке.', 'line'=>2],
            ['allow'=>true, 'on_topic'=>true, 'reason'=>'ok']
        );
        $this->ask(['intent'=>'chat','turn'=>['source'=>'local_check', 'review'=>['passed'=>0,'total'=>1],
            'error'=>['line'=>2,'kind'=>'runtime','message'=>'NameError']]])
            ->assertOk()->assertJsonPath('line',2);
        Http::assertSentCount(3);
        $this->assertSame('observation', $this->calls()[0]['rejection']);
        $this->assertSame(Http::recorded()[0][0]['input'], Http::recorded()[1][0]['input']);
    }

    public function test_reviewer_can_request_a_fresh_implementation_without_forwarding_rejected_code(): void
    {
        $this->sequence(
            ['kind'=>'snippet','answer'=>'Считаем варианты.','snippet'=>'return length(options)'],
            ['allow'=>false,'on_topic'=>true,'reason'=>'implementation'],
            ['kind'=>'snippet','answer'=>'Используй встроенную функцию.','snippet'=>'return len(options)'],
            ['allow'=>true,'on_topic'=>true,'reason'=>'ok']
        );
        $this->ask(['intent'=>'chat'])->assertOk()->assertJsonPath('example','return len(options)');
        Http::assertSentCount(4);
        $this->assertSame('implementation', $this->calls()[1]['rejection']);
        $this->assertStringNotContainsString('length(options)', Http::recorded()[2][0]['input']);
        $this->assertStringNotContainsString('length(options)', Http::recorded()[3][0]['input']);
    }

    public function test_cache_only_reuses_verified_public_rules_with_identical_context(): void
    {
        Http::fake(function ($request) {
            $input = json_decode($request['input'], true);
            $reply = isset($input['draft']) ? ['on_topic'=>true,'allow'=>true,'reason'=>'ok'] : ['kind'=>'rules','answer'=>'**Порыв** меняет шаг.', 'sources'=>['Погода']];
            return Http::response(['usage'=>['input_tokens'=>10, 'output_tokens'=>2, 'total_tokens'=>12],
                'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>json_encode($reply)]]]]]);
        });
        $base = ['intent'=>'chat','code'=>null,'question'=>'Как работает ветер?', 'history'=>[],
            'controls'=>['public_faq'=>true], 'chapters'=>['Погода'=>'Ветер меняет шаг.']];
        $this->ask($base)->assertOk()->assertJsonPath('cached',false);
        $this->ask($base)->assertOk()->assertJsonPath('cached',true)->assertJsonPath('tokens',0);
        $this->ask(['chapters'=>['Погода'=>'Новые правила.']] + $base)->assertOk()->assertJsonPath('cached',false);
        $this->ask(['code'=>'print(1)'] + $base)->assertOk()->assertJsonPath('cached',false);
        $this->ask(['history'=>[['question'=>'А вчера?']]] + $base)->assertOk()->assertJsonPath('cached',false);
        Http::assertSentCount(8);
    }

    public function test_snippet_is_placed_and_normalized_before_independent_review(): void
    {
        $this->stub([
            'kind'=>'snippet', 'edit'=>['start'=>5, 'end'=>5], 'line'=>5,
            'snippet'=>"\x60\x60\x60python\nreturn a + 1\n\x60\x60\x60",
            'answer'=>'Исправь последнюю строку. Прибавь единицу к аргументу.',
        ]);
        $this->ask(['intent'=>'chat', 'code'=>"# Имя\n\n\ndef increment(a):\n    return b + 1"])
            ->assertOk()->assertJsonPath('edit.start', 5)->assertJsonPath('example', '    return a + 1');
        $requests = Http::recorded();
        $schema = $requests[0][0]['text']['format']['schema'];
        $this->assertContains('edit', $schema['required']);
        $this->assertSame(['start','end'], $schema['properties']['edit']['anyOf'][0]['required']);
        $this->assertFalse($schema['properties']['edit']['anyOf'][0]['additionalProperties']);
        $review = json_decode($requests[1][0]['input'], true);
        $this->assertStringContainsString('5|    return b + 1', $review['code']);
        $this->assertSame('    return a + 1', $review['draft']['snippet']);
        $this->assertSame(['format'], $this->calls()[0]['repairs']);
        Http::assertSentCount(2);
    }

    public function test_unsupported_sentence_can_be_removed_but_never_skips_review(): void
    {
        $kept = 'Условие проверяет свободную клетку перед шагом.';
        $this->sequence(
            ['kind'=>'explain','answer'=>"Начало пути в (84, 105). $kept"],
            ['on_topic'=>true, 'allow'=>false, 'reason'=>'clarity'],
            ['kind'=>'explain','answer'=>"\x60return x + 7\x60. $kept"],
            ['on_topic'=>true, 'allow'=>true, 'reason'=>'ok']
        );
        $this->ask(['intent'=>'chat'])->assertOk()->assertJsonPath('answer', $kept);
        $requests = Http::recorded();
        foreach ([1, 3] as $i) {
            $this->assertSame($kept, json_decode($requests[$i][0]['input'], true)['draft']['answer']);
        }
        $this->assertSame(['coordinates'], $this->calls()[0]['repairs']);
        $this->assertSame(['quotation'], $this->calls()[2]['repairs']);
        $this->assertSame('clarity', $this->calls()[1]['rejection']);
        Http::assertSentCount(4);
    }

    public function test_fix_requires_one_bounded_edit_but_explanation_forbids_code(): void
    {
        $this->sequence(
            ['kind'=>'snippet','snippet'=>'print(x)','answer'=>'Попробуй так.','edit'=>['start'=>2,'end'=>4]],
            ['kind'=>'snippet','snippet'=>'print(x)','answer'=>'Теперь так.','edit'=>null],
            ['kind'=>'snippet','snippet'=>'print(x)','answer'=>'Вот пример.','edit'=>['start'=>2,'end'=>2]]
        );
        $this->ask(['intent'=>'chat', 'turn'=>['source'=>'local_check','action'=>'fix']])
            ->assertOk()->assertJsonPath('guided', true)->assertJsonPath('example', null);
        $this->assertSame(['implementation','implementation'], array_column($this->calls(), 'rejection'));
        $this->ask(['intent'=>'chat', 'turn'=>['source'=>'local_check','action'=>'explain']])
            ->assertOk()->assertJsonPath('guided', true)->assertJsonPath('example', null);
        $schema = Http::recorded()[2][0]['text']['format']['schema']['properties'];
        $this->assertNotContains('snippet', $schema['kind']['enum']);
        $this->assertSame('null', $schema['edit']['type']);
        Http::assertSentCount(3);
    }

    public function test_cleaning_format_never_allows_unsafe_code_or_a_whole_solution(): void
    {
        $this->sequence(
            ['kind'=>'snippet','answer'=>'Проверим.', 'snippet'=>"\x60\x60\x60python\nopen('log')\n\x60\x60\x60"],
            ['kind'=>'snippet','answer'=>'Пример.', 'snippet'=>"\x60\x60\x60\ndef make_move(): return 1\n\x60\x60\x60"]
        );
        foreach ([0, 1] as $_) {
            $this->ask(['intent'=>'chat'])->assertOk()->assertJsonPath('example', null);
        }
        Http::assertSentCount(2);
    }
}
