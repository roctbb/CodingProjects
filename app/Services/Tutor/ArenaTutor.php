<?php

namespace App\Services\Tutor;

use App\Services\Ai\Connection;
use App\Services\Ai\OutputTokenLimit;
use Illuminate\Support\Facades\Cache;

final class ArenaTutor
{
    use TutorCalls;

    private const USAGE_PURPOSE = 'arena_tutor';

    // Keep room for two 25 s provider calls within Arena's 115 s read timeout.
    private const REVISION_DEADLINE_SECONDS = 58;
    private const ALGORITHM_TOKENS = 1600;
    private const FINAL_REJECTIONS = ['off_topic','solution','unsafe','mode'];

    private const OFF_TOPIC = [
        'kind'=>'off_topic', 'guided'=>true, 'line'=>null, 'example'=>null,
        'answer'=>'Я помогаю только с этой игрой. Спроси о правилах, своём боте или результате хода.',
    ];

    // Fixed categories keep both the usage journal and retry instructions free of model text.
    private const REVISIONS = [
        'quotation'=>'Перескажи поведение словами без цитат кода. Укажи номер строки, если он известен.',
        'coordinates'=>'Опиши взаимное положение словами без новых пар чисел. В примере разбери ровно заданную ситуацию. Для записи используй только наблюдения из кадра.',
        'diagnosis'=>'Перепроверь номер строки и процитируй короткое выражение дословно. Назови одно условие ошибки, которое следует из кода, и способ его проверить. Не угадывай значения в конкретном запуске.',
        'observation'=>'Сначала сверяй приложенную проверку. При ошибке назови строку и точную локальную правку в рамках режима. Иначе назови реальную команду, доступность, клетку шага, если известна, и результат. Не проси заново найти записанный факт.',
        'implementation'=>'Перепроверь фрагмент на граничном случае из правил. Сохрани существующие условия и выбор ученика. Проверь все ограничения перехода, индексы, роль и доступность полей. Дай короткую законченную правку.',
        'evidence'=>'Используй только подтверждённые сведения и укажи подходящие разделы. При нехватке данных задай уточнение.',
        'clarity'=>'Ответь на конкретный вопрос. Если разрешён код и замысел известен, покажи работающую функцию или ветку вместо общих слов и повторного print.',
        'strategy'=>'Оставь выбор тактики ученику. Реализуй только явно заданное им поведение. Если его нет, объясни существующую ветку или задай один вопрос о недостающем условии без вариантов тактики.',
        'format'=>'Сократи объяснение, убери разметку и ссылки. Разрешённый код помести только в snippet, максимум 20 строк и 1600 символов. Не добавляй точку входа.',
    ];

    private const EXAMPLES = [
        'queue' => "from collections import deque\nline = deque(['Аня', 'Лев'])\nline.popleft()",
        'set' => "cities = set()\ncities.add('Тула')\nprint('Тула' in cities)",
        'pairs' => "price = {(1, 2): 50}\nprint(price.get((1, 2)))",
        'sort' => "goods = [('чай', 90), ('сок', 70)]\nprint(sorted(goods, key=lambda item: item[1]))",
        'trace' => "print('До проверки', value)",
        'index' => "letters = ['А', 'Б', 'В']\nprint(len(letters), letters[2])",
    ];

    public function ask(array $data): array
    {
        $user = (int)$data['user_id'];
        $request = $data['request_id'];
        $model = $data['model'] ?? config('tutor.model');
        unset($data['user_id'], $data['request_id'], $data['model']);
        $fallback = ['answer'=>'Опиши один пример. Что ты ожидал, что получилось и какую строку ты уже проверил?',
            'line'=>null, 'example'=>null, 'guided'=>true];
        if ($data['intent'] === 'chat') {
            $fallback['answer'] = 'Уточни, пожалуйста, о каком правиле или действии героя ты спрашиваешь. Если нужна помощь с кодом, опиши, что ты уже попробовал.';
        } elseif ($data['intent'] === 'rules') {
            $fallback['answer'] = 'В этом разборе не удалось подтвердить правило. Уточни, какие герои и события участвовали в ситуации.';
        } elseif ($data['intent'] === 'idea') {
            $fallback['answer'] = 'Выбери действие сам. Какое условие ты уже придумал и на каком шаге нужна помощь с Python?';
        }
        if (config('tutor.guided_only')) return $fallback;
        $settings = $this->settings->all();
        $provider = $settings['provider'];
        $connection = Connection::resolve($provider, $settings['providers'][$provider]);
        abort_if(empty($connection['key']), 503);
        $version = hash('sha256', hash_file('sha256', resource_path('tutor/arena/answer.txt'))
            .hash_file('sha256', resource_path('tutor/arena/check.txt'))
            .hash_file('sha256', resource_path('tutor/arena/draft.txt')));
        $key = $this->faqKey($data, $model, $provider, $version);
        if ($key && ($hit = Cache::get($key))) {
            return $hit + ['cached'=>true, 'tokens'=>0, 'cost_usd'=>0, 'model'=>$model];
        }
        $meter = app(Usage::class);
        $id = $meter->begin($user, $request);
        $calls = [];
        try {
            $reply = $this->generate($data, $model, $user, $provider, $connection, $calls,
                fn ($usage) => $meter->checkpoint($id, $usage),
                fn ($tokens, $prior) => $meter->reserve($id, $tokens, $prior));
        } catch (\RuntimeException|\JsonException $error) {
            if ($error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) throw $error;
            if ($calls && ($error instanceof \JsonException || $error instanceof OutputTokenLimit
                || $calls[array_key_last($calls)]['output_tokens'] === self::OUTPUT_TOKENS)) {
                $calls[array_key_last($calls)]['rejection'] = 'incomplete';
                abort(502, 'arena_tutor_incomplete');
            }
            abort(502);
        } finally {
            $reason = $calls[array_key_last($calls)]['rejection'] ?? null;
            $meter->finish($id, $this->usage($calls) + [
                'prompt_version'=>$version, 'intent'=>$data['intent'],
                'retried'=>count(array_keys(array_column($calls, 'stage'), 'answer', true)) > 1,
                'final_rejection'=>$reason,
            ]);
        }
        if ($reply === null && $this->canWriteCode($data)) {
            $fallback['answer'] = $this->codeFallback($reason, $data);
        }
        if ($key && ($reply['kind'] ?? '') === 'rules' && !$reply['line'] && !$reply['goal'] && !$reply['example']) {
            Cache::put($key, $reply, now()->addHours(6));
        }
        return ($reply ?? $fallback) + ['cached'=>false, 'tokens'=>$this->usage($calls)['total_tokens'],
            'model'=>$calls[0]['model'] ?? $model, 'cost_usd'=>$this->cost($calls)];
    }

    private function canWriteCode(array $data): bool
    {
        return $data['mode'] === 'learn' && in_array($data['intent'], ['chat', 'idea'], true)
            && ($data['turn']['action'] ?? '') !== 'explain';
    }

    /** A budget hint only. The mode, schema and reviewer still determine what code is allowed.
     * @return 'algorithm'|'code'|null
     */
    private function implementationRequest(array $data): ?string
    {
        if (!$this->canWriteCode($data)) return null;
        if (($data['turn']['action'] ?? '') === 'fix') return 'code';
        $question = $data['question'];
        if (preg_match('~\b(?:без\s+(?:готового\s+)?(?:кода|решения|программ|реализаци)'
            .'|не\s+(?:код|пиши)|только\s+(?:подсказк|логику|объясн))~iu', $question)) return null;

        $write = preg_match('~\b(?:напиш|реализуй|исправ|допиш|перепиш|сдела|добав|оптимиз)~iu', $question);
        if (!$write && preg_match('~\b(?:объясн|подсказк|понять|разобраться|как\s+работа'
            .'|како\w*\s+алгоритм|нуж(?:ен|на)\s+ли\b)~iu', $question)) return null;
        $ask = $write || preg_match('~\b(?:дай(?:те)?\b|покаж|нуж(?:ен|на)|хочу)~iu', $question);
        if (!$ask) return null;
        $algorithm = preg_match('~\b(?:алгоритм|bfs\b|dfs\b|поиск\w*\s+(?:в\s+ширину|в\s+глубину|пути|кратчайш)'
            .'|обход\w*\s+(?:граф|карт|пол[ея]))~iu', $question);
        if ($algorithm && empty($data['turn']['action']) && ($data['turn']['source'] ?? 'draft') === 'draft') {
            return 'algorithm';
        }
        return $write || $algorithm || preg_match('~\b(?:код\b|функци|реализаци)~iu', $question) ? 'code' : null;
    }

    private function codeFallback(?string $reason, array $data): string
    {
        // Never repeat unverified model text, exception messages or logs.
        $line = $data['turn']['error']['line'] ?? null;
        $hasLine = is_int($line) && $line > 0 && !empty($data['code'])
            && $line <= substr_count($data['code'], "\n") + 1;
        $message = match ($reason) {
            'strategy' => 'Я могу написать ветку по твоему правилу. При каком условии герой должен выполнить выбранное тобой действие?',
            'solution' => 'Бота собираешь ты. Выбери одну функцию и опиши, что она получает и что должна вернуть. Я помогу с реализацией.',
            'diagnosis', 'invalid_line', 'observation' => ($hasLine ? "Проверка отметила строку {$line}. " : '')
                .'Не удалось подтвердить причину. Какое значение ты ожидал увидеть перед ошибкой?',
            'coordinates' => 'Нужно сверить индексы с картой. Выдели обращение к клетке и укажи, какой индекс вызывает вопрос.',
            'incomplete' => 'Фрагмент не поместился в ответ. Можно разобрать один шаг функции. Какие данные он получает и что должен вернуть?',
            'evidence' => 'Я не смог подтвердить это по правилам. Как называется нужная команда или поле в описании игры?',
            'format', 'quotation', 'clarity', 'implementation' => 'Не удалось подготовить проверенный пример. Выдели один цикл или условие и опиши ожидаемый результат.',
            default => 'Не удалось проверить ответ. Можно разобрать одну ошибку, условие или функцию твоего бота.',
        };
        foreach (array_reverse($data['history']) as $row) {
            if (!($row['same_chat'] ?? false) || ($row['slot'] ?? null) !== $data['slot']
                || ($row['character'] ?? null) !== ($data['character'] ?? null)) continue;
            if (($row['answer'] ?? '') === $message) {
                return 'Попробуем на одном ходе. Какие данные получает твоя функция и какой результат ты ждёшь на этих данных?';
            }
            break;
        }
        return $message;
    }

    private function faqKey(array $data, string $model, string $provider, string $version): ?string
    {
        if (!empty($data['history']) || !empty($data['goal']) || !empty($data['code']) || !empty($data['turn'])
            || $data['mode'] === 'debug' || !in_array($data['intent'], ['rules','chat'], true)
            || (empty($data['controls']['public_faq']) && !in_array(mb_strtolower(trim($data['question'])), [
                'как начисляются очки?', 'как определяется победитель?', 'сколько длится игра?', 'как устроена карта?',
            ], true))) return null;

        return 'arena:faq:'.hash('sha256', serialize([$provider, $model, config('tutor.check_model'),
            config('tutor.effort'), $data, $version]));
    }

    private function cost(array $calls): ?float
    {
        $rates = config('tutor.arena_rates');
        $sum = 0;
        foreach ($calls as $call) {
            $rate = $rates[$call['model']] ?? [];
            if (!is_numeric($rate['input'] ?? null) || !is_numeric($rate['output'] ?? null)
                || $call['input_tokens'] === null || $call['output_tokens'] === null) return null;
            $cached = $call['cached_input_tokens'] ?? 0;
            $sum += ($call['input_tokens'] - $cached) * $rate['input']
                + $cached * ($rate['cached'] ?? $rate['input']) + $call['output_tokens'] * $rate['output'];
        }
        return round($sum / 1000000, 8);
    }

    private function generate(array $data, string $model, int $user, string $provider, array $connection, array &$calls,
        callable $checkpoint, callable $reserve): ?array
    {
        $rules = $data['intent'] === 'rules';
        $chapters = array_keys($data['chapters'] ?? []);
        $priorExplanation = collect($data['history'])->contains(fn ($row) =>
            ($row['same_chat'] ?? false) && ($row['kind'] ?? '') === 'explain');
        $examples = !$rules && $data['mode'] !== 'debug' && empty($data['turn']['action'])
            && ($data['intent'] !== 'chat' || $priorExplanation)
            ? self::EXAMPLES : [];
        $kinds = ['hint','explain','clarify','redirect','reset','off_topic'];
        if ($data['mode'] !== 'debug') $kinds[] = 'rules';
        if ($examples) $kinds[] = 'example';
        $snippets = $this->canWriteCode($data);
        if ($snippets) $kinds[] = 'snippet';
        $data['examples'] = $examples;
        $input = $data;
        unset($input['controls']);
        if ($points = ArenaAnswerGuard::questionPoints($data)) {
            $input['question_points'] = $points;
        }
        // Prefix long drafts in the two model inputs only. All evidence, range and
        // quotation checks still use the exact bytes from the editor.
        if ($snippets && substr_count($data['code'] ?? '', "\n") >= 4) {
            $lines = explode("\n", $data['code']);
            foreach ($lines as $i => $line) $lines[$i] = ($i + 1).'|'.$line;
            $input['code'] = implode("\n", $lines);
            $input['numbered'] = true;
        }
        $placement = $snippets && !empty($data['code'])
            ? ['anyOf'=>[$this->object(['start'=>['type'=>'integer'], 'end'=>['type'=>'integer']]), ['type'=>'null']]]
            : ['type'=>'null'];
        $answer = $this->payload('answer', [
            'answer'=>['type'=>'string'], 'line'=>['type'=>['integer','null']],
            'kind'=>['type'=>'string','enum'=>$kinds],
            'goal'=>['type'=>['string','null']],
            'sources'=>['type'=>'array', 'items'=>['type'=>'string','enum'=>[...$chapters, 'API']]],
            'snippet'=>$snippets ? ['type'=>['string','null']] : ['type'=>['string','null'],'enum'=>[null]],
            'edit'=>$placement,
            'card'=>['type'=>['string','null'],'enum'=>[null, ...array_keys($examples)]],
        ], $input, false, 'tutor/arena');
        $answer['model'] = $model;
        if ($points) {
            $answer['instructions'] .= "\nЕсли в условии есть препятствие, проверь по главам, какие виды преград действуют для этого действия. Когда название общее, уточни коротко, что именно мешает и какое похожее препятствие является исключением. Отдельно сверь законность исходной позиции и цели. Не добавляй условия, которых нет в источниках.";
        }
        // Allow reasoning room only for requested algorithms. The visible
        // snippet limit, the reviewer and the number of attempts stay fixed.
        $implementation = $this->implementationRequest($data);
        if ($implementation === 'algorithm') {
            $answer['max_output_tokens'] = self::ALGORITHM_TOKENS;
            $answer['instructions'] .= "\nДля выбранного алгоритма напиши одну самостоятельную функцию до 15 строк. Сохрани параметры автора. Проверку допустимости перехода можно передать как функцию. Объясни её аргументы и результат. В поиске пути достаточно вернуть расстояния либо предков. Проверяй границы и посещённые клетки. Не добавляй пример запуска, восстановление пути или выбор команды, если этого не просили.";
        }
        $check = $this->payload('check', [
            'on_topic'=>['type'=>'boolean'], 'allow'=>['type'=>'boolean'],
            'reason'=>['type'=>'string','enum'=>['ok', ...self::FINAL_REJECTIONS, ...array_keys(self::REVISIONS)]],
        ], $input, false, 'tutor/arena');

        // A previous message may predate draft comparison. Never infer that
        // the program stayed the same simply because the marker is absent.
        if (isset($data['code']) && in_array($data['turn']['source'] ?? '', ['draft', 'local_check'], true)
            && collect($data['history'])->contains(fn ($row) => ($row['same_chat'] ?? false)
                && ($row['slot'] ?? null) === $data['slot']
                && ($row['character'] ?? null) === ($data['character'] ?? null))) {
            $comparison = "\n".file_get_contents(resource_path('tutor/arena/draft.txt'));
            $answer['instructions'] .= $comparison;
            $check['instructions'] .= $comparison
                ."\nЗа необоснованную самокоррекцию или выдуманные изменения файла верни diagnosis.";
        }

        $deadline = hrtime(true) + self::REVISION_DEADLINE_SECONDS * 1_000_000_000;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $prior = $this->usage($calls);
            if ($attempt === 2 && (!$prior['complete'] || hrtime(true) > $deadline)) return null;
            try {
                $reserved = $this->reservePair($answer, $check, $reserve, $prior, $provider, $connection);
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                if ($attempt === 2 && $error->getStatusCode() === 429) return null;
                throw $error;
            }
            // Near a quota, reservePair may itself make two token-count requests.
            if ($attempt === 2 && hrtime(true) > $deadline) return null;
            try {
                $draft = $this->call('answer', $answer, $provider, $connection, $calls, $checkpoint, $user);
            } catch (OutputTokenLimit $limit) {
                // Use the existing revision slot, never retry a timeout, invalid
                // JSON, interrupted review or an unaccounted provider response.
                if ($implementation === null || !$this->usage($calls)['complete']) throw $limit;
                $calls[array_key_last($calls)]['rejection'] = 'incomplete';
                if ($attempt === 2) return null;
                $answer['instructions'] .= "\nЛимит ответа. Начни заново. Дай одну самостоятельную часть алгоритма до 10 строк с параметрами и результатом, например проверку одного перехода. В одной фразе укажи границу и что останется собрать. Сохрани формат и ограничения режима.";
                continue;
            }
            $index = array_key_last($calls);
            if ($snippets && ($draft['kind'] ?? '') === 'snippet' && is_string($draft['snippet'] ?? null)) {
                $clean = ArenaAnswerGuard::cleanSnippet($draft['snippet'], $data, $draft['edit'] ?? null);
                if ($clean !== $draft['snippet']) {
                    $draft['snippet'] = $clean;
                    $calls[$index]['repairs'][] = 'format';
                }
            }
            if (is_string($draft['answer'] ?? null)) $draft['answer'] = trim($draft['answer']);
            $reason = $this->validateDraft($draft, $data, $kinds, $chapters);
            if ($reason !== null && ($shorter = ArenaAnswerGuard::withoutUnsupportedSentence($draft, $data, $reason)) !== null) {
                $draft['answer'] = $shorter;
                $calls[$index]['repairs'][] = $reason;
                $reason = $this->validateDraft($draft, $data, $kinds, $chapters);
            }
            if ($reason === null) {
                $review = $check;
                $review['input'] = json_encode($input + ['draft'=>$draft], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                if (strlen($review['input']) - strlen($check['input']) > self::DRAFT_BYTES) {
                    $calls[array_key_last($calls)]['rejection'] = 'format';
                    return null;
                }
                $reserve($reserved, $prior);
                $verdict = $this->call('check', $review, $provider, $connection, $calls, $checkpoint, $user);
                $reason = $this->reviewReason($verdict);
            }
            if ($reason === null) return $this->approved($draft, $data);
            $calls[array_key_last($calls)]['rejection'] = $reason;
            if ($reason === 'off_topic') return self::OFF_TOPIC;
            if ($attempt === 2 || !isset(self::REVISIONS[$reason])) return null;
            // The checker may consider an API lookup to be code in rules
            // mode. Permit one plain-language version without widening access.
            if ($rules && $reason === 'format' && ($draft['kind'] ?? '') === 'rules'
                && $calls[array_key_last($calls)]['stage'] === 'check') {
                $answer['instructions'] .= "\nПерескажи факт из названной главы обычными словами. Назови имена полей и тип ключа словами, поясни случай отсутствия. Без программных выражений, вызовов, скобок и обратных кавычек. Сохрани режим правил и укажи источники.";
                continue;
            }
            if (in_array($reason, ['strategy','format','implementation'], true) && !$snippets) return null;

            // Generate afresh from the original question. Never pass rejected text or
            // model-written instructions to a new generation or its independent reviewer.
            $answer['instructions'] .= "\nПереформулируй ответ. ".self::REVISIONS[$reason];
        }
        return null;
    }

    private function reviewReason(array $verdict): ?string
    {
        if (!is_bool($verdict['on_topic'] ?? null)) return 'invalid_review';
        if (!$verdict['on_topic']) return 'off_topic';
        $reason = $verdict['reason'] ?? null;
        if (($verdict['allow'] ?? null) === true && $reason === 'ok') return null;
        if (($verdict['allow'] ?? null) !== false || !is_string($reason)) return 'invalid_review';
        if (isset(self::REVISIONS[$reason]) || in_array($reason, self::FINAL_REJECTIONS, true)) {
            return $reason;
        }
        return 'invalid_review';
    }

    private function validateDraft(array $draft, array $data, array $kinds, array $chapters): ?string
    {
        $text = $draft['answer'] ?? null;
        $line = $draft['line'] ?? null;
        $card = $draft['card'] ?? null;
        $kind = $draft['kind'] ?? ($card ? 'example' : 'hint');
        if ($kind === 'off_topic') return 'off_topic';
        if (!in_array($kind, $kinds, true) || ($card !== null && $kind !== 'example')
            || ($card !== null && (!is_string($card) || !isset($data['examples'][$card])))) return 'mode';
        if ($data['intent'] === 'rules' && !in_array($kind, ['rules','clarify','redirect'], true)) return 'mode';
        $snippet = $draft['snippet'] ?? null;
        if ($kind === 'snippet') {
            if (!is_string($snippet) || trim($snippet) === '') return 'format';
            if ($reason = ArenaAnswerGuard::snippetRejection($snippet, $data)) return $reason;
            $edit = $draft['edit'] ?? null;
            if ($edit !== null) {
                $start = $edit['start'] ?? null;
                $end = $edit['end'] ?? null;
                if (!is_int($start) || !is_int($end) || count($edit) !== 2 || empty($data['code'])
                    || $start < 1 || $end < $start - 1 || $end - $start >= 20
                    || $end > substr_count($data['code'], "\n") + 1) return 'implementation';
            } elseif (($data['turn']['action'] ?? '') === 'fix' && !empty($data['code'])) {
                return 'implementation';
            }
        } elseif ($snippet !== null || isset($draft['edit'])) {
            return 'mode';
        }
        $rules = $kind === 'rules';
        $sources = $draft['sources'] ?? [];
        if (!is_array($sources) || count($sources) > 4 || ($rules && !$sources)) return 'evidence';
        foreach ($sources as $source) {
            if (!is_string($source) || !in_array($source, [...$chapters, 'API'], true)) return 'evidence';
        }
        if (!is_string($text) || trim($text) === '' || mb_strlen($text) > ($rules ? 2600 : 1200)) return 'format';
        $turn = $data['turn'] ?? [];
        if (($turn['source'] ?? '') === 'local_check' && !empty($turn['review'])) {
            $recorded = $turn['error']['line'] ?? null;
            if (is_int($recorded) && $recorded > 0 && !empty($data['code'])
                && $recorded <= substr_count($data['code'], "\n") + 1 && $line !== $recorded) {
                return 'observation';
            }
        }
        if ($line !== null && (!is_int($line) || $line < 1 || empty($data['code'])
            || $line > substr_count($data['code'], "\n") + 1)) return 'invalid_line';
        return ArenaAnswerGuard::rejection($text, $data, $sources);
    }

    private function approved(array $draft, array $data): array
    {
        $goal = $draft['goal'] ?? null;
        if (!is_string($goal) || mb_strlen($goal) > 500 || !str_contains($data['question'], $goal)
            || $data['mode'] !== 'learn') $goal = null;
        return [
            'answer'=>trim($draft['answer']), 'line'=>$draft['line'] ?? null,
            'example'=>$draft['snippet'] ?? $data['examples'][$draft['card'] ?? ''] ?? null,
            'edit'=>$draft['edit'] ?? null,
            'guided'=>false,
            'kind'=>$draft['kind'] ?? (isset($draft['card']) ? 'example' : 'hint'),
            'goal'=>$goal, 'sources'=>array_values(array_unique($draft['sources'] ?? [])),
        ];
    }
}
