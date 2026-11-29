<?php

// Run against a migrated PostgreSQL database. The chat uses session-local, empty copies of its tables.
use App\Services\TaskChat;
use App\Task;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, $error->getMessage().PHP_EOL);
    exit(1);
});
if (DB::connection()->getDriverName() !== 'pgsql') {
    throw new RuntimeException('This regression check requires PostgreSQL.');
}

foreach (['code_submissions', 'code_execution_runs', 'code_test_reports', 'solutions', 'task_chat_messages', 'users'] as $table) {
    DB::statement("CREATE TEMP TABLE $table AS SELECT * FROM $table WITH NO DATA");
}
$task = new Task();
$task->id = 1;
$scope = ['course_id' => 1, 'task_id' => 1, 'user_id' => 1];
$submission = (string) Str::uuid();
DB::table('code_submissions')->insert($scope + ['id' => $submission, 'files' => '[]', 'created_at' => now()]);

$diagnostic = "A\0\0B".'\\u0000'."\\\0C";
$report = json_encode(['passed' => 0, 'total' => 2, 'tests' => [
    ['verdict' => 'compilation_error', 'error' => ['type' => 'inline', 'text' => $diagnostic]],
    ['actual' => ['text' => "PRIVATE\0OUTPUT"]],
]], JSON_THROW_ON_ERROR);

foreach (['native', 'archive'] as $source) {
    $id = (string) Str::uuid();
    DB::table('code_execution_runs')->insert([
        'id' => $id, 'submission_id' => $submission, 'state' => 'completed', 'created_at' => now(),
        'snapshot' => '{"check_type":"tests","points":10}', 'legacy_report' => $source === 'archive' ? $report : null,
    ]);
    if ($source === 'native') {
        DB::table('code_test_reports')->insert(['id' => $id, 'report' => $report]);
    }
    $page = $app->make(TaskChat::class)->page(1, $task, 1);
    $check = collect($page['events'])->firstWhere('run', $id);
    if (($check['compiler_error'] ?? null) !== str_replace("\0", '␀', $diagnostic)
        || (string) $check['passed'] !== '0' || (string) $check['total'] !== '2'
        || str_contains(json_encode($page, JSON_THROW_ON_ERROR), 'PRIVATE')) {
        throw new RuntimeException("Incorrect $source chat summary.");
    }
}
echo "PostgreSQL chat checks passed for native and archived reports.\n";
