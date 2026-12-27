<?php

namespace Tests\Feature;

use App\CodeSubmission;
use App\Solution;
use App\Task;
use App\User;
use Carbon\Carbon;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DeadlineFeatureCase;

class BestTaskResultTest extends DeadlineFeatureCase
{
    private const BASE = '/insider/courses/1/tasks/11';
    private const SECRET = 'best-result-test-secret-best-result-test-secret';

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('CREATE UNIQUE INDEX best_result_course_stats ON course_student_points(course_id,student_id)');
        DB::statement('CREATE UNIQUE INDEX best_result_lesson_stats ON lesson_student_stats(course_id,lesson_id,student_id)');
        config(['services.geekexecutor_secret' => self::SECRET, 'code_checking.ai_detection_enabled' => false]);
        Storage::fake('code_checking');
        Storage::fake('code_originals');
    }

    public static function weakerResults(): array
    {
        return [
            'partial score' => [3, 'partially done'],
            'no passed tests' => [0, 'partially done'],
            'execution error' => [0, 'execution error'],
        ];
    }

    #[DataProvider('weakerResults')]
    public function test_new_code_version_preserves_the_best_grade_and_xp(int $points, string $state): void
    {
        DB::table('tasks')->where('id', 11)->update(['is_code' => true]);
        $this->actingAs(User::findOrFail(2))->putJson(self::BASE.'/checker/private', [
            'language' => 'python', 'check_type' => 'tests',
            'test_config' => ['tests' => [['input' => '', 'output' => "5\n", 'is_public' => true]]],
        ])->assertOk();

        $best = $this->submitCode('print(5)');
        $this->acceptResult($best, 10, 'done');
        $bestSolution = CodeSubmission::findOrFail($best['id'])->solution_id;
        $this->assertBestResult($best['id']);

        Carbon::setTestNow(now()->addMinute());
        $weaker = $this->submitCode('print(0)');
        $this->assertBestResult($best['id']);
        $this->acceptResult($weaker, $points, $state);
        // A repeated callback must not change which submission supplies the grade.
        $this->acceptResult($weaker, $points, $state);
        $this->assertBestResult($best['id']);

        $this->assertSame(10, Solution::findOrFail($bestSolution)->evaluatedMark());
        if ($state !== 'execution error') {
            $weakerSolution = CodeSubmission::findOrFail($weaker['id'])->solution_id;
            $this->assertNotSame($bestSolution, $weakerSolution);
            $this->assertSame($points, Solution::findOrFail($weakerSolution)->evaluatedMark());
            $this->assertDatabaseCount('solutions', 2);
        }
        $this->assertTaskHeading();
        $this->assertTeacherReport();
    }

    public function test_new_manually_graded_answer_preserves_the_best_grade_and_xp(): void
    {
        $this->actingAs(User::findOrFail(1))->post(self::BASE.'/solution', ['text' => 'Первое решение'])
            ->assertRedirect();
        $best = Solution::sole();
        $this->actingAs(User::findOrFail(2))->post('/insider/courses/1/solution/'.$best->id, ['mark' => 10])
            ->assertRedirect();

        Carbon::setTestNow(now()->addMinute());
        $this->actingAs(User::findOrFail(1))->post(self::BASE.'/solution', ['text' => 'Новая версия'])
            ->assertRedirect();
        $weaker = Solution::where('id', '!=', $best->id)->sole();
        $this->assertBestResult('solution-'.$best->id);
        $this->actingAs(User::findOrFail(2))->post('/insider/courses/1/solution/'.$weaker->id, ['mark' => 3])
            ->assertRedirect();
        $this->assertBestResult('solution-'.$best->id);
        $this->assertSame(10, $best->fresh()->evaluatedMark());
        $this->assertSame(3, $weaker->fresh()->evaluatedMark());
        $this->assertTaskHeading();
        $this->assertTeacherReport();
    }

    private function submitCode(string $code): array
    {
        return $this->actingAs(User::findOrFail(1))->postJson(self::BASE.'/code-submissions', [
            'request_id' => (string) Str::uuid(), 'code' => $code,
        ])->assertCreated()->json();
    }

    private function acceptResult(array $submission, int $points, string $state): void
    {
        $body = json_encode(['execution_id' => $submission['execution_id'], 'state' => $state,
            'points' => $points, 'comment' => 'Результат проверки'], JSON_THROW_ON_ERROR);
        $token = JWT::encode(['iss' => 'geekexecutor', 'aud' => 'codingprojects', 'purpose' => 'execution-result',
            'iat' => time(), 'exp' => time() + 60, 'body_sha256' => hash('sha256', $body)], self::SECRET, 'HS256');
        $this->call('POST', '/api/executor/executions/'.$submission['execution_id'].'/result', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $body)->assertOk();
    }

    private function assertBestResult(string $best): void
    {
        $this->actingAs(User::findOrFail(1))->getJson(self::BASE.'/code-submissions')->assertOk()
            ->assertJsonPath('task_outcome.label', 'Решение принято')
            ->assertJsonPath('task_outcome.score', '10 / 10')
            ->assertJsonPath('best_attempt.id', $best);
        $this->assertTrue(Task::findOrFail(11)->isFullDone(1));
        $this->assertDatabaseHas('course_student_points', ['course_id' => 1, 'student_id' => 1, 'points' => 10]);
        $this->assertDatabaseHas('lesson_student_stats', ['course_id' => 1, 'student_id' => 1, 'lesson_id' => 1, 'points' => 10]);
        $this->assertSame(10, User::findOrFail(1)->score());
    }

    private function assertTaskHeading(): void
    {
        $response = $this->get('/insider/courses/1/steps/1?task=11')->assertOk();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $outcome = (new \DOMXPath($dom))->query('//*[@id="task11"]//*[@data-task-outcome]')->item(0);
        $this->assertNotNull($outcome);
        $this->assertStringContainsString('Решение принято', $outcome->textContent);
        $this->assertStringContainsString('10 / 10', $outcome->textContent);
    }

    private function assertTeacherReport(): void
    {
        $response = $this->actingAs(User::findOrFail(2))
            ->get('/insider/courses/1/report?student=1&lesson=1')->assertOk();
        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $score = (new \DOMXPath($dom))->query('//*[@id="student1"]//li[contains(@class,"report-task-row")]'
            .'[.//a[contains(@href,"/tasks/11/student/1")]]//*[contains(@class,"report-task-mark")]')->item(0);
        $this->assertNotNull($score);
        $this->assertSame('10 / 10', trim($score->textContent));
    }
}
