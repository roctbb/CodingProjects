<?php

namespace App\Http\Controllers;

use App\Services\Tutor\ArenaTutor;
use App\Services\Tutor\Usage;
use App\User;
use Illuminate\Http\Request;

final class ArenaTutorController extends Controller
{
    public function __invoke(Request $request, ArenaTutor $tutor)
    {
        $key = (string) config('tutor.arena_secret');
        $time = (string) $request->header('X-Arena-Time');
        $body = $request->getContent();
        abort_if(strlen($body) > 160000, 413);
        abort_unless(strlen($key) >= 32 && ctype_digit($time) && abs(time() - (int)$time) <= 90
            && hash_equals(hash_hmac('sha256', $time.'.'.$body, $key), (string)$request->header('X-Arena-Signature')), 403);
        // Only the signed body may supply the identity or the context.
        $payload = json_decode($body, true);
        abort_unless(is_array($payload), 422);
        if (($payload['operation'] ?? null) === 'limits') {
            $id = validator($payload, ['user_id'=>'required|integer|min:1'])->validate()['user_id'];
            abort_unless(User::whereKey($id)->where('role','student')->exists(), 403);
            return response()->json(app(Usage::class)->status((int)$id))->header('Cache-Control', 'no-store');
        }
        $data = validator($payload, [
            'user_id'=>'required|integer|min:1', 'request_id'=>'required|uuid',
            'question'=>'required|string|max:1200', 'mode'=>'required|in:learn,debug,reference',
            'intent'=>'required|in:chat,debug,idea,turn,reference,rules',
            'goal'=>'nullable|string|max:500',
            'chapters'=>'required_if:intent,rules|array|max:24', 'chapters.*'=>'string|max:5000',
            'model'=>'nullable|string|in:gpt-6.1-sol,gpt-6.1-terra',
            'game'=>'required|string|max:128', 'rules'=>'required|string|max:4000',
            'slot'=>'required|string|max:64', 'character'=>'nullable|string|max:64',
            'code'=>'nullable|string|max:16000', 'turn'=>'nullable|array',
            'controls'=>'sometimes|array:entrypoints,steps_field,public_faq,empty_cell',
            'controls.entrypoints'=>'sometimes|array|max:64',
            'controls.entrypoints.*'=>['string','regex:/^[A-Za-z_][A-Za-z_0-9]{0,63}$/D'],
            'controls.steps_field'=>['nullable','string','regex:/^[A-Za-z_][A-Za-z_0-9]{0,63}$/D'],
            'controls.public_faq'=>'sometimes|boolean',
            'controls.empty_cell'=>'sometimes|string|size:1',
            'history'=>'present|array|max:15', 'history.*'=>'array',
        ])->validate();
        abort_unless(User::whereKey($data['user_id'])->where('role','student')->exists(), 403);
        abort_if(($data['mode'] === 'reference' && !in_array($data['intent'], ['chat','rules','reference'], true))
            || ($data['mode'] === 'debug' && !in_array($data['intent'], ['chat','debug','turn'], true)), 403);
        if ($data['mode'] === 'reference' || in_array($data['intent'], ['rules','reference'], true)) {
            unset($data['code'], $data['turn'], $data['goal']);
        } elseif (is_array($data['turn']['state'] ?? null)) {
            // Preserve empty dictionaries and lists exactly as the signed game adapter sent them.
            $data['turn']['state'] = json_decode($body)->turn->state;
        }
        return response()->json($tutor->ask($data))->header('Cache-Control', 'no-store');
    }
}
