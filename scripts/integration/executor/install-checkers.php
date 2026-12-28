<?php
/** Operator-only migration. Read {before, plan, registry} on stdin, dry-run by default. */
use App\Services\CodeChecking\Configuration;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (!in_array(array_slice($argv, 1), [[], ['--apply'], ['--restore']], true)) {
    throw new InvalidArgumentException('Use --apply, --restore, or no arguments to validate.');
}
$mode = $argv[1] ?? '--dry-run';
$payload = json_decode(stream_get_contents(STDIN), true, 128, JSON_THROW_ON_ERROR);
$before = array_column($payload['before'], null, 'task_id');
$plan = $payload['plan'];
$registry = $payload['registry'];
if (!$before || count($before) !== count($payload['before']) || array_diff_key($before, $plan)
    || array_diff_key($plan, $before)) {
    throw new RuntimeException('Each original checker needs exactly one target.');
}
ksort($before, SORT_NUMERIC);
$counts = ['io'=>0, 'suite'=>0, 'changed'=>0, 'unchanged'=>0];
$configuration = app(Configuration::class);
DB::beginTransaction();
try {
    if (DB::getDriverName() === 'pgsql') {
        DB::statement("SET LOCAL lock_timeout = '2s'");
        DB::statement("SET LOCAL statement_timeout = '10s'");
    }
    foreach ($before as $id=>$original) {
        $current = DB::table('code_task_checkers')->where('task_id', $id)->lockForUpdate()->first();
        $task = DB::table('tasks')->where('id', $id)->first(['max_mark']);
        $config = $original['config'];
        $next = $plan[$id];
        $language = $config['language'];
        $maximum = (int) ($task->max_mark ?? 0);
        $source = $config['test_config'];
        $prior = $registry[$source['suite_version']][$source['suite_id']] ?? null;
        if (!$current || !$task || $config['check_type'] !== 'tests' || $config['test_mode'] !== 'suite'
            || ($prior['language'] ?? null) !== $language || $prior['points'] !== $maximum) {
            throw new RuntimeException("Unexpected source or changed task $id");
        }
        $target = $next['test_config'];
        if ($next['test_mode'] === 'io') {
            if (!in_array($language, ['python','cpp'], true)) throw new RuntimeException("Unsupported language $id");
            $target = $configuration->io($target, $maximum);
        } elseif ($next['test_mode'] === 'suite') {
            $entry = $registry[$target['suite_version']][$target['suite_id']] ?? null;
            if ($entry !== $prior || $target['language'] !== $language || $target['points'] !== $maximum
                || count($target) !== 4 || !preg_match('/^[a-z][a-z0-9-]+$/D', $target['suite_id'])) {
                throw new RuntimeException("Incorrect installed checker $id");
            }
        } else {
            throw new RuntimeException("Unsupported checker mode $id");
        }
        ++$counts[$next['test_mode']];
        $config['test_mode'] = $next['test_mode'];
        $config['test_config'] = $target;
        $encoded = json_encode($config, JSON_THROW_ON_ERROR);
        $revision = hash('sha256', $encoded);
        $restoring = $mode === '--restore';
        $expected = $restoring ? $revision : $original['revision'];
        $destination = $restoring ? $original['revision'] : $revision;
        $existing = json_decode($current->config, true, 128, JSON_THROW_ON_ERROR);
        if ($current->revision === $destination && $existing === ($restoring ? $original['config'] : $config)) {
            ++$counts['unchanged'];
            continue;
        }
        if ($current->revision !== $expected || $existing !== ($restoring ? $config : $original['config'])) {
            throw new RuntimeException("Checker $id changed, refusing to overwrite it.");
        }
        DB::table('code_task_checkers')->where('task_id', $id)->update([
            'revision'=>$destination,
            'config'=>$restoring ? json_encode($original['config'], JSON_THROW_ON_ERROR) : $encoded,
            'updated_at'=>$restoring ? $original['updated_at'] : now(),
        ]);
        ++$counts['changed'];
    }
    if ($mode === '--dry-run') DB::rollBack();
    else DB::commit();
    echo json_encode(['mode'=>$mode] + $counts, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    DB::rollBack();
    fwrite(STDERR, 'Checker installation rolled back. '.get_class($error).' at task '.($id ?? '?').PHP_EOL);
    if ($error instanceof Illuminate\Validation\ValidationException) {
        fwrite(STDERR, json_encode(array_keys($error->errors())).PHP_EOL);
    }
    exit(1);
}
