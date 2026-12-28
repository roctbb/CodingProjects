<?php

namespace App\Services\Tutor;

use App\Services\Ai\AiSettings;
use App\Services\Ai\ApiClient;
use Illuminate\Support\Arr;

trait TutorCalls
{
    private const DRAFT_BYTES = 8192;
    private const OUTPUT_TOKENS = 1200;

    public function __construct(private ApiClient $api, private AiSettings $settings) {}

    private function object(array $fields): array
    {
        return ['type'=>'object','properties'=>$fields,'required'=>array_keys($fields),'additionalProperties'=>false];
    }

    private function payload(string $stage, array $fields, array $data, bool $canCheck, string $directory = "tutor"): array
    {
        $model = config($stage === 'check' ? 'tutor.check_model' : 'tutor.model');
        $effort = config('tutor.effort');
        $instruction = file_get_contents(resource_path("$directory/$stage.txt"));
        if ($directory === 'tutor' && ($canCheck || !empty($data['review_basis']))) {
            $file = $canCheck ? "$stage-review" : 'missing-source';
            $instruction .= "\n".file_get_contents(resource_path("tutor/$file.txt"));
        }
        return ['model'=>$model,'store'=>false,'max_output_tokens'=>self::OUTPUT_TOKENS,'instructions'=>$instruction,
            'reasoning'=>['effort'=>$effort],'input'=>json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
            'text'=>['format'=>['type'=>'json_schema','name'=>"tutor_$stage",'strict'=>true,'schema'=>$this->object($fields)]]];
    }

    private function reservePair(array $answer, array $check, callable $reserve, array $prior, string $provider, array $settings): int
    {
        $allowance = $answer['max_output_tokens'] + $check['max_output_tokens'] + self::DRAFT_BYTES + 32;
        $upper = $allowance;
        foreach ([$answer, $check] as $payload) {
            $upper += strlen(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) + 1024;
        }
        try {
            $reserve($upper, $prior);
            return $upper;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            if ($error->getStatusCode() !== 429) throw $error;
        }
        $reserve($allowance, $prior);
        $settings['endpoint'] = rtrim($settings['endpoint'], '/').'/input_tokens';
        $total = $allowance;
        foreach ([$answer, $check] as $payload) {
            $count = $this->api->create(Arr::only($payload, ['model','instructions','input','text','reasoning']),
                $provider, $settings, 8, self::USAGE_PURPOSE, api: 'input_tokens');
            if (!is_int($count['input_tokens'] ?? null) || $count['input_tokens'] <= 0) {
                throw new \RuntimeException('AI returned an invalid input token count');
            }
            $total += $count['input_tokens'];
        }
        $reserve($total, $prior);
        return $total;
    }

    private function call(string $stage, array $payload, string $provider, array $settings, array &$calls, ?callable $checkpoint, ?int $userId): array
    {
        $model = $payload['model'];
        $effort = $payload['reasoning']['effort'];
        $index = count($calls);
        $calls[] = ['stage'=>$stage,'model'=>$model,'reasoning_effort'=>$effort,'input_tokens'=>null,'output_tokens'=>null,
            'total_tokens'=>null,'cached_input_tokens'=>null,'reasoning_tokens'=>null];
        if ($checkpoint) $checkpoint($this->usage($calls));
        $observe = function ($usage,$requestId,$resolvedModel) use (&$calls,$index,$checkpoint) {
            $call = &$calls[$index];
            if ($requestId) $call['provider_request_id'] = $requestId;
            if (is_string($resolvedModel)) $call['model'] = $resolvedModel;
            foreach (['input_tokens','output_tokens','total_tokens','input_tokens_details.cached_tokens','output_tokens_details.reasoning_tokens'] as $path) {
                $value = data_get($usage,$path);
                $key = $path==='input_tokens_details.cached_tokens' ? 'cached_input_tokens' : last(explode('.',$path));
                if (is_int($value) && $value>=0) $call[$key]=$value;
            }
            if ($call['total_tokens']===null && $call['input_tokens']!==null && $call['output_tokens']!==null)
                $call['total_tokens']=$call['input_tokens']+$call['output_tokens'];
            if ($checkpoint) $checkpoint($this->usage($calls));
        };
        $result = $this->api->create($payload,$provider,$settings,25,self::USAGE_PURPOSE,observeUsage:$observe,userId:$userId);
        $text='';
        foreach ($result['output'] ?? [] as $message) {
            if (($message['type'] ?? null)!=='message') continue;
            foreach ($message['content'] ?? [] as $part) if (($part['type'] ?? null)==='output_text') $text.=$part['text'];
        }
        $json=json_decode($text,true,flags:JSON_THROW_ON_ERROR);
        if (!is_array($json)) throw new \RuntimeException('Invalid tutor response');
        return $json;
    }

    private function usage(array $calls): array
    {
        $total = static function ($key) use ($calls) {
            $counts = array_column($calls,$key);
            return in_array(null,$counts,true) ? null : array_sum($counts);
        };
        $known=0;
        foreach ($calls as $call) $known += $call['total_tokens'] ?? (($call['input_tokens'] ?? 0)+($call['output_tokens'] ?? 0));
        return ['complete'=>$total('total_tokens')!==null,'known_tokens'=>$known,'total_tokens'=>$total('total_tokens'),
            'input_tokens'=>$total('input_tokens'),'output_tokens'=>$total('output_tokens'),'calls'=>$calls];
    }

}
