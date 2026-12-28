<?php

namespace App\Services\Tutor;

use App\Services\Ai\Connection;
use Illuminate\Support\Facades\Cache;

final class ArenaTutor
{
    use TutorCalls;

    private const USAGE_PURPOSE = 'arena_tutor';

    // Keep room for two 25 s provider calls within Arena's 115 s read timeout.
    private const REVISION_DEADLINE_SECONDS = 58;
    private const FINAL_REJECTIONS = ['off_topic','solution','strategy','unsafe','mode'];

    private const OFF_TOPIC = [
        'kind'=>'off_topic', 'guided'=>true, 'line'=>null, 'example'=>null,
        'answer'=>'Я помогаю только с этой игрой. Спроси о правилах, своём боте или результате хода.',
    ];

    // Fixed categories keep both the usage journal and retry instructions free of model text.
    private const REVISIONS = [
        'quotation'=>'Перескажи поведение словами без цитат кода. Укажи номер строки, если он известен.',
        'coordinates'=>'Объясни правило без числовых примеров координат. Оставь только факты из проверяемой ситуации.',
        'diagnosis'=>'Перепроверь номер строки и процитируй короткое выражение дословно. Назови одно условие ошибки, которое следует из кода, и способ его проверить. Не угадывай значения в конкретном запуске.',
        'evidence'=>'Используй только подтверждённые сведения и укажи подходящие разделы. При нехватке данных задай уточнение.',
        'clarity'=>'Уточни объяснение. Если в учебном режиме ученик просит реализацию своего приёма, дай один короткий snippet с пояснением.',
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
        $key = $this->faqKey($data, $model, $provider);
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
            abort(502);
        } finally {
            $meter->finish($id, $this->usage($calls));
        }
        if ($key && ($reply['kind'] ?? '') === 'rules' && !$reply['line'] && !$reply['goal'] && !$reply['example']) {
            Cache::put($key, $reply, now()->addHours(6));
        }
        return ($reply ?? $fallback) + ['cached'=>false, 'tokens'=>$this->usage($calls)['total_tokens'],
            'model'=>$calls[0]['model'] ?? $model, 'cost_usd'=>$this->cost($calls)];
    }

    private function faqKey(array $data, string $model, string $provider): ?string
    {
        if (!empty($data['history']) || !empty($data['goal']) || !empty($data['code']) || !empty($data['turn'])
            || $data['mode'] === 'debug' || !in_array($data['intent'], ['rules','chat'], true)
            || !in_array(mb_strtolower(trim($data['question'])), [
                'как начисляются очки?', 'как определяется победитель?', 'как работает лёд?',
                'как работает ветер?', 'как забрать подарок?', 'как работает туман?',
                'сколько длится игра?', 'как устроена карта?', 'что делает эльф?',
            ], true)) return null;

        return 'arena:faq:'.hash('sha256', serialize([$provider, $model, config('tutor.check_model'),
            config('tutor.effort'), $data, hash_file('sha256', resource_path('tutor/arena/answer.txt')),
            hash_file('sha256', resource_path('tutor/arena/check.txt'))]));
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
        $examples = !$rules && $data['mode'] !== 'debug' && ($data['intent'] !== 'chat' || $priorExplanation)
            ? self::EXAMPLES : [];
        $kinds = ['hint','explain','clarify','redirect','reset','off_topic'];
        if ($data['mode'] !== 'debug') $kinds[] = 'rules';
        if ($examples) $kinds[] = 'example';
        $snippets = $data['mode'] === 'learn' && in_array($data['intent'], ['chat', 'idea'], true);
        if ($snippets) $kinds[] = 'snippet';
        $data['examples'] = $examples;
        // Associative JSON decoding loses the distinction between {} and [].
        // Restore the engine's dictionaries for both models, keeping arrays for the PHP guard.
        $input = $data;
        if ($data['game'] === 'sleigh_chase_v1' && ($data['turn']['source'] ?? null) === 'local_check') {
            foreach (['covered', 'moves'] as $field) {
                if (($input['turn']['state'][$field] ?? null) === []) {
                    $input['turn']['state'][$field] = (object) [];
                }
            }
        }
        $answer = $this->payload('answer', [
            'answer'=>['type'=>'string'], 'line'=>['type'=>['integer','null']],
            'kind'=>['type'=>'string','enum'=>$kinds],
            'goal'=>['type'=>['string','null']],
            'sources'=>['type'=>'array', 'items'=>['type'=>'string','enum'=>[...$chapters, 'API']]],
            'snippet'=>$snippets ? ['type'=>['string','null']] : ['type'=>['string','null'],'enum'=>[null]],
            'card'=>['type'=>['string','null'],'enum'=>[null, ...array_keys($examples)]],
        ], $input, false, 'tutor/arena');
        $answer['model'] = $model;
        $check = $this->payload('check', [
            'on_topic'=>['type'=>'boolean'], 'allow'=>['type'=>'boolean'],
            'reason'=>['type'=>'string','enum'=>['ok', ...self::FINAL_REJECTIONS, ...array_keys(self::REVISIONS)]],
        ], $input, false, 'tutor/arena');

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
            $draft = $this->call('answer', $answer, $provider, $connection, $calls, $checkpoint, $user);
            $reason = $this->validateDraft($draft, $data, $kinds, $chapters);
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
            if ($reason = ArenaAnswerGuard::snippetRejection($snippet)) return $reason;
        } elseif ($snippet !== null) {
            return 'mode';
        }
        $rules = $kind === 'rules';
        $sources = $draft['sources'] ?? [];
        if (!is_array($sources) || count($sources) > 4 || ($rules && !$sources)) return 'evidence';
        foreach ($sources as $source) {
            if (!is_string($source) || !in_array($source, [...$chapters, 'API'], true)) return 'evidence';
        }
        if (!is_string($text) || trim($text) === '' || mb_strlen($text) > ($rules ? 2600 : 1200)) return 'format';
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
            'guided'=>false,
            'kind'=>$draft['kind'] ?? (isset($draft['card']) ? 'example' : 'hint'),
            'goal'=>$goal, 'sources'=>array_values(array_unique($draft['sources'] ?? [])),
        ];
    }
}
