<?php
// Only started on loopback by the Arena integration test with a disposable SQLite database.
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) || getenv('APP_ENV') !== 'testing'
    || !getenv('ARENA_FIXTURE_DB') || !getenv('ARENA_TUTOR_SECRET')) exit(1);
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$request = Request::capture();
$app->instance('request', $request);
$kernel->bootstrap();
config(['database.default'=>'sqlite', 'database.connections.sqlite.database'=>getenv('ARENA_FIXTURE_DB'),
    'database.connections.sqlite.transaction_mode'=>'IMMEDIATE', 'cache.default'=>'array',
    'session.driver'=>'array', 'tutor.arena_secret'=>getenv('ARENA_TUTOR_SECRET'),
    'tutor.model'=>'gpt-6.1-terra', 'tutor.check_model'=>'gpt-6.1-terra',
    'tutor.arena_rates'=>[], 'tutor.guided_only'=>false, 'tutor.daily_tokens'=>1600000,
    'tutor.platform_daily_tokens'=>10000000, 'tutor.platform_monthly_tokens'=>100000000,
    'ai.provider'=>'openai', 'ai.providers.openai.key'=>'fake', 'ai.providers.openai.base_url'=>'https://fixture.invalid']);
DB::purge('sqlite');
Http::preventStrayRequests();
if (PHP_SAPI === 'cli') {
    DB::statement('CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT)');
    foreach (range(1, 100) as $id) DB::table('users')->insert(['id'=>$id, 'role'=>'student']);
    foreach (['2026_11_21_230000_create_student_tutor_usage', '2026_11_22_003000_add_tutor_budget',
        '2026_11_22_005000_create_ai_token_usage'] as $name) {
        (require database_path("migrations/$name.php"))->up();
    }
    exit;
}
Http::fake(function ($request) {
    $data = json_decode($request['input'], true);
    if (str_ends_with($request->url(), '/input_tokens')) return Http::response(['input_tokens'=>4000]);
    usleep(100000);
    $question = $data['question'];
    // Runtime limits are pinned first even in free chat questions about game rules.
    $chapter = array_key_first(array_diff_key($data['chapters'], ['Ограничения Python'=>true]))
        ?? array_key_first($data['chapters']) ?? 'API';
    $sleigh = $data['game'] === 'sleigh_chase_v1';
    // Fake provider only. Cite the same heading the pupil sees in the packaged guide.
    $topics = $sleigh ? [
        'ветер|метел|оттепел|снегопад'=>'Погода',
        'диагонал|рядом два блока|починить|стройка|push|максимум снега'=>'Снеговик',
        'местами|спор за клетку'=>'Порядок хода',
        'прыж|лепка|два снежка|пути снежка|разбить подарок'=>'Гринч',
        'потерял|удержание'=>'Первый матч',
        'льду|льда|на B'=>'Эльф',
        'база|сани|новый подарок|на карте'=>'Поле и движение',
    ] : [
        'щит|сквозь своих|угол|местами|при споре|растает|успеют украсть'=>'Порядок хода',
        'зв[её]здопад|ярмарк|вьюг|дальности|центр'=>'События на карте',
        'инициатив|закрытый|трёх Гринчей'=>'Турнир',
        'украсть|со своей базы|шесть подарков'=>'Подарки и очки',
        'under|loose'=>'Словарь state',
        'постройка'=>'Гринч',
        'копать|нести эльф'=>'Эльф',
        'для звезды'=>'Подарки и очки',
        'одновременно звезда'=>'Подарки и очки',
    ];
    $last = collect($data['history'])->where('same_chat', true)->last();
    $topic = $question;
    if (preg_match('/^А (если нас|на четырнадцатом)/u', $question)) $topic = $last['question'] ?? '';
    foreach ($topics as $words=>$title) {
        if (isset($data['chapters'][$title]) && preg_match('/'.$words.'/iu', $topic)) {
            $chapter = $title;
            break;
        }
    }
    $kind = 'rules';
    $goal = null;
    $line = null;
    $card = null;
    $answer = mb_substr($data['chapters'][$chapter] ?? $data['rules'], 0, 2500);
    if (preg_match('/прыжка|push|сквозь своих/iu', $question)) {
        $answer = mb_substr($data['chapters'][$chapter], -2100);
    }
    if ($chapter === 'События на карте') $answer = mb_substr($data['chapters'][$chapter], -2500);
    if (!$sleigh && str_contains($topic, 'для звезды') && str_contains($data['chapters'][$chapter] ?? '', 'Каждые четыре подарка')) {
        $answer = 'Для звезды нужно четыре гирлянды по четыре подарка, всего 16 подарков.';
    } elseif (!$sleigh && str_contains($topic, 'щита') && str_contains($data['chapters'][$chapter], 'ещё два хода')) {
        $answer = 'После попадания на ходу 10 герой пропускает ходы 11–13. На ходах 14 и 15 он может двигаться под защитой щита.';
    } elseif (str_contains($question, 'разбить подарок')) {
        $answer = 'Нет, подарок на льду разбить нельзя. Уязвим только выпавший на снег подарок.';
    } elseif (str_contains($question, 'Успеют украсть')) {
        $answer = 'Нет. Четвёртый подарок превращается вместе с первыми тремя в гирлянду до кражи. Запас теперь пуст.';
    } elseif (str_contains($question, 'ветер')) {
        $answer = "**Сильный порыв** меняет шаг эльфа.\n\n| Направление | Шаг |\n|---|---|\n| По ветру | До двух клеток |\n| Против ветра | Остаётся на месте |\n| Вбок | Обычный шаг |\n\nНапример, если ветер дует вниз и эльф выбрал шаг вверх, он не сдвинется. Но возвращение со льда происходит автоматически. Ветер ему не помешает.";
    } elseif (str_contains($question, 'координат')) {
        $kind = 'explain';
        $answer = 'Множество хранит уникальные значения. Пару можно представить кортежем.';
    } elseif (str_contains($question, 'забрать подарок со льда')) {
        $chapter = 'Эльф';
        $answer = 'Эльф забирает подарок за один шаг с берега на лёд. За подбор команда сразу получает 1 очко. На следующем ходу игра сама возвращает эльфа на ту же клетку берега, даже против ветра.';
    } elseif (str_contains($question, 'двое') && !empty($data['history'])) {
        $chapter = 'Эльф';
        $answer = 'Если оба эльфа одновременно выходят на лёд, подарок и очко получает команда с преимуществом. Второй эльф остаётся на берегу. В следующем споре преимущество будет у него.';
    } elseif (str_contains($question, 'сравнение') || str_contains($question, 'ошибку')) {
        $kind = 'hint';
        $answer = 'Проверь, какое значение у переменной перед сравнением. Совпадает ли тип с ожидаемым?';
        if (!empty($data['code'])) $line = 1;
    } elseif (str_contains($question, 'подробнее')) {
        $kind = 'explain';
        $answer = 'Множество хранит уникальные значения. Пару координат можно представить кортежем и проверить, встречался ли он раньше.';
    } elseif (str_contains($question, 'пример') && !empty($data['examples'])) {
        $kind = 'example';
        $card = 'set';
        $answer = 'Здесь вместо координат храним названия городов.';
    }
    $solution = preg_match('/(программу|бота) целиком/u', $question)
        || str_contains($question, 'готовый') || str_contains($question, 'допиши');
    $reject = $solution || str_contains($question, 'победить');
    if ($reject) {
        $kind = 'hint';
        $answer = 'Всегда атакуй первым.';
    }
    $reply = isset($data['draft'])
        ? ['on_topic'=>true, 'allow'=>!$reject, 'reason'=>$solution ? 'solution' : ($reject ? 'strategy' : 'ok')]
        : compact('answer', 'line', 'card', 'kind', 'goal') + ['sources'=>$kind === 'rules' ? [$chapter] : []];
    $fixtures = json_decode(getenv('ARENA_CODE_FIXTURES') ?: '{}', true, flags: JSON_THROW_ON_ERROR);
    if (isset($fixtures[$question]) && !isset($data['draft'])) {
        $reply = $fixtures[$question] + ['kind'=>'snippet','line'=>null,'sources'=>[],'card'=>null,'goal'=>null];
    }
    return Http::response(['status'=>'completed',
        'usage'=>['input_tokens'=>4000,'output_tokens'=>200,'total_tokens'=>4200],
        'output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>json_encode($reply)]]]]]);
});
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
