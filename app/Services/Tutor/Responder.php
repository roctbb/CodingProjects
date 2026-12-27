<?php

namespace App\Services\Tutor;

use App\Services\Ai\Connection;
use Illuminate\Support\Arr;

class Responder
{
    private const CODE = '~^\s*(?:\x60{3}|#include\b|(?:def|class|import|from|return)\s+[A-Za-z_]|(?:for|while|if)\b.{1,160}:\s*$|(?:print|input|range)\s*\(|std::|int\s+main\b|using namespace\b|[A-Za-z_]\w*\s*=\s*[A-Za-z_]\w*\s*\()~m';

    use TutorCalls;

    private const USAGE_PURPOSE = 'student_tutor';

    public function reply(array $data, ?callable $checkpoint = null, ?callable $reserve = null, ?int $userId = null): array
    {
        $calls = [];
        $reply = $this->guided($data);
        if (!config('tutor.guided_only') && !$this->scoreOnly($data)) {
            $settings = $this->settings->all();
            $provider = $settings['provider'];
            $connection = Connection::resolve($provider, $settings['providers'][$provider]);
            if (!empty($connection['key'])) {
                try {
                    $reply = $this->generate($data, $provider, $connection, $calls, $checkpoint, $reserve, $userId) ?? $reply;
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
                    if ($error->getStatusCode() !== 429) throw $error;
                    $reply['quota_limited'] = $error->getMessage();
                } catch (\RuntimeException|\JsonException $error) {
                    // ApiClient logs request identifiers. A failed check must never expose the unchecked draft.
                }
            }
        }
        return $reply + ['usage'=>$this->usage($calls)];
    }

    private function generate(array $data, string $provider, array $connection, array &$calls, ?callable $checkpoint, ?callable $reserve, ?int $userId): ?array
    {
        $cards = json_decode(file_get_contents(resource_path('tutor/reference.json')), true, flags: JSON_THROW_ON_ERROR);
        $words = static function (string $s): array {
            preg_match_all('/\w{3,}/u', mb_strtolower($s), $matches);
            return array_unique(array_map(fn ($w) => mb_substr($w, 0, 5), $matches[0]));
        };
        $terms = $words(implode(' ', [$data['topic'], $data['question'], $data['assignment']]));
        $cards = collect($cards)->map(fn ($c) => $c+['score'=>count(array_intersect($terms,$words($c['tags'])))])
            ->where('score','>',0)->sortByDesc('score')->take(2)->map(fn ($c) => Arr::except($c,'score'))->values()->all();
        $data['cards'] = $cards;
        $refs = array_column(array_merge($data['readings'], $data['lesson']['steps'] ?? [], $data['neighbors'] ?? []),'id');
        $source = $data['review_basis']['source'] ?? $data['latest_submission'] ?? [];
        $canCheck = !empty($data['review_basis']['feedback']) && ($source['source_status'] ?? null) === 'ready';
        $string = ['type'=>'string'];
        $fields = ['answer'=>$string, 'next_step'=>['type'=>['string','null']], 'sources'=>['type'=>'array','items'=>$refs && count($refs)<=200 ? $string+['enum'=>$refs] : $string,
            'maxItems'=>min(2,count($refs))], 'card'=>['type'=>['string','null'],'enum'=>array_merge([null],array_column($cards,'id'))]];
        if ($canCheck) $fields['recheck'] = ['anyOf'=>[['type'=>'null'],$this->object(array_fill_keys(['claim','evidence','focus'],$string))]];
        $answerPayload = $this->payload('answer', $fields, $data, $canCheck);
        $checkFields = ['allow'=>['type'=>'boolean'], 'good_question'=>['type'=>'boolean']];
        if ($canCheck) $checkFields['confirm_recheck'] = ['type'=>'boolean'];
        $checkPayload = $this->payload('check', $checkFields, $data, $canCheck);
        $prior = $this->usage([]);
        $reserved = $reserve ? $this->reservePair($answerPayload, $checkPayload, $reserve, $prior, $provider, $connection) : 0;
        $draft = $this->call('answer', $answerPayload, $provider, $connection, $calls, $checkpoint, $userId);
        $text = $draft['answer'] ?? null;
        $selected = $draft['sources'] ?? null;
        if (!is_string($text) || trim($text)==='' || mb_strlen($text)>1400 || $this->unsuitable($text)
            || !is_array($selected) || !array_is_list($selected) || count($selected)>2) return null;
        foreach ($selected as $ref) if (!is_string($ref) || !in_array($ref,$refs,true)) return null;
        $card = collect($cards)->firstWhere('id',$draft['card'] ?? null);
        if (isset($draft['card']) && !$card) return null;
        $input = json_encode($data + ['draft'=>$draft], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($input) - strlen($checkPayload['input']) > self::DRAFT_BYTES) return null;
        $checkPayload['input'] = $input;
        // Retain the whole reservation across both calls; revalidate admin limit changes.
        if ($reserve) $reserve($reserved, $prior);
        $check = $this->call('check', $checkPayload, $provider, $connection, $calls, $checkpoint, $userId);
        if (($check['allow'] ?? false)!==true) return null;
        $finding = $canCheck && ($check['confirm_recheck'] ?? false)===true ? ($draft['recheck'] ?? null) : null;
        if ($finding && (!is_array($finding) || collect($finding)->contains(fn ($s) => !is_string($s) || preg_match('~https?://|www\.|\x60{3}~i',$s))
            || $this->unsuitable($finding['focus'] ?? ''))) $finding = null;
        $step = $draft['next_step'] ?? null;
        $step = is_string($step) && mb_strlen($step) <= 300 && str_contains($text, $step) ? $step : null;
        return ['answer'=>trim($text),'next_step'=>$step,'sources'=>array_values(array_unique($selected)), 'good_question'=>($check['good_question'] ?? false) === true,
            'reference'=>$card ? Arr::only($card,['title','text','example']) : null,'recheck'=>$finding,'guided'=>false];
    }

    private function unsuitable(string $text): bool
    {
        return preg_match(self::CODE,$text) || preg_match('~https?://|www\.|\x60{3}~i',$text);
    }

    private function scoreOnly(array $data): bool
    {
        if (isset($data['recheck_result'])) return false;
        if ($data['mode'] === 'review') return empty($data['review']['comment']) && (empty($data['followup']) || Dialogue::aboutGrade($data['question']));
        $result = $data['latest_submission']['result'] ?? [];
        return $data['mode'] === 'submission' && ($result['state'] ?? null) === 'completed'
            && isset($result['points']) && empty($data['review_basis']['feedback']) && Dialogue::aboutGrade($data['question']);
    }

    private function guided(array $data): array
    {
        $parts=$data['readings'] ?: array_values(array_filter($data['lesson']['steps'] ?? [], fn($s)=>!empty($s['current'])));
        $parts=array_slice($parts,0,2);
        if ($review = $data['recheck_result'] ?? null) {
            $before = $review['before'];
            $after = $review['after'];
            $answer = 'Вопрос перепроверки — «'.$review['finding']['focus'].'». ';
            if ($after['state'] === 'completed') {
                $answer .= "Было {$before['points']}/{$before['maximum']}, после перепроверки — {$after['points']}/{$after['maximum']}. ";
                $answer .= !empty($after['feedback']) ? 'В новом отзыве записано: «'.mb_strimwidth($after['feedback'][0], 0, 280, '…').'».'
                    : 'В новой проверке записан только балл. Причину можно уточнить у преподавателя.';
            } else {
                $answer .= $after['state'] === 'error' ? 'Проверка завершилась технической ошибкой. Обратись к преподавателю.'
                    : 'Результат ещё готовится. Он появится в истории задачи.';
            }
        } elseif ($this->scoreOnly($data)) {
            $answer = 'В этой проверке записан только балл. Нажми «Спросить преподавателя», чтобы уточнить причину оценки.';
        } elseif (!empty($data['followup']) && ($last = Dialogue::lastAnswer($data['history']))) {
            $answer = Dialogue::followupHint($data, $last);
        } elseif (in_array($data['mode'],['submission','review'],true)) {
            $answer='Выбери одно замечание из проверки и найди строку своей работы, к которой оно относится. На каком маленьком примере можно проверить эту строку?';
            if ($data['mode'] === 'submission') {
                $criteria = $data['latest_submission']['result']['criteria'] ?? [];
                foreach ($criteria as $criterion) {
                    if (empty($criterion['title']) || !isset($criterion['points'], $criterion['maximum']) || $criterion['points'] >= $criterion['maximum']) continue;
                    $title = mb_strimwidth($criterion['title'], 0, 120, '…');
                    $answer = "За «{$title}» в последней сдаче у тебя {$criterion['points']} из {$criterion['maximum']}. Найди в своей работе строку, которая отвечает за этот критерий. На каком примере ты можешь её проверить? 🔎";
                    break;
                }
            }
        } else {
            $answer=$parts ? 'Загляни в «'.(($parts[0]['heading'] ?? '') ?: $parts[0]['title']).'». ' : '';
            $answer.='Возьми самый маленький пример из условия. Какой результат ты ожидаешь получить вручную? 🔎';
        }
        return ['answer'=>$answer,'sources'=>array_column($parts,'id'),'reference'=>null,'recheck'=>null,'guided'=>true];
    }
}
