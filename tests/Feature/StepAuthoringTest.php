<?php

namespace Tests\Feature;

use App\Lesson;
use App\ProgramStep;
use App\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StepAuthoringTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::unprepared(<<<'SQL'
            CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, role TEXT, email_verified_at TEXT);
            CREATE TABLE programs (id INTEGER PRIMARY KEY);
            CREATE TABLE courses (id INTEGER PRIMARY KEY, program_id INTEGER);
            CREATE TABLE course_teachers (course_id INTEGER, user_id INTEGER, hidden_from_stats INTEGER DEFAULT 0);
            CREATE TABLE lessons (id INTEGER PRIMARY KEY, program_id INTEGER, start_date TEXT);
            CREATE TABLE program_steps (id INTEGER PRIMARY KEY, program_id INTEGER, lesson_id INTEGER, sort_index INTEGER,
                name TEXT, description TEXT, theory TEXT, notes TEXT, video_url TEXT, start_date TEXT,
                is_notebook INTEGER DEFAULT 0, created_at TEXT, updated_at TEXT);
            INSERT INTO users VALUES (1, 'Teacher', 'teacher', '2026-01-01');
            INSERT INTO programs VALUES (1);
            INSERT INTO courses VALUES (1, 1);
            INSERT INTO course_teachers (course_id, user_id) VALUES (1, 1);
            INSERT INTO lessons VALUES (1, 1, NULL);
            SQL);
        $this->actingAs(User::findOrFail(1));
    }

    protected function tearDown(): void
    {
        DB::disconnect('sqlite');
        parent::tearDown();
    }

    #[DataProvider('notebookValues')]
    public function test_create_and_edit_save_the_selected_format(array $format, bool $notebook): void
    {
        $theory = $notebook ? "{\n\"nbformat\":4,\"cells\":[]\n}" : "# Heading\n\nParagraph\r\nNext line";
        $data = ['name' => 'Step', 'theory' => $theory, 'notes' => 'Teacher notes'] + $format;
        $this->post('/insider/courses/1/lessons/1/create', $data)
            ->assertRedirect()->assertSessionHasNoErrors();
        $step = ProgramStep::sole();
        $expectedTheory = $notebook ? str_replace(["\n", "\r"], '', $theory) : $theory;
        $this->assertSame($notebook, (bool) $step->is_notebook);
        $this->assertSame($expectedTheory, $step->theory);

        // Start from the opposite format so unchecking an existing notebook is covered.
        $step->is_notebook = !$notebook;
        $step->save();
        $this->post('/insider/courses/1/steps/'.$step->id.'/edit', $data)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($notebook, (bool) $step->fresh()->is_notebook);
        $this->assertSame($expectedTheory, $step->fresh()->theory);
    }

    public static function notebookValues(): array
    {
        return [
            'unchecked toggle' => [['notebook' => '0'], false],
            'legacy omitted checkbox' => [[], false],
            'boolean false' => [['notebook' => false], false],
            'checked toggle' => [['notebook' => 'yes'], true],
            'legacy checked checkbox' => [['notebook' => 'on'], true],
            'numeric true' => [['notebook' => '1'], true],
        ];
    }

    public function test_default_step_created_with_array_data_keeps_markdown(): void
    {
        $step = ProgramStep::createStep(Lesson::findOrFail(1), [
            'name' => 'Introduction', 'theory' => "# Heading\n\nParagraph", 'notes' => '',
        ]);
        $this->assertFalse((bool) $step->fresh()->is_notebook);
        $this->assertSame("# Heading\n\nParagraph", $step->fresh()->theory);
    }
}
