<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Course;
use App\Models\CourseAnswer;
use App\Models\CourseQuestion;
use App\Models\StudentAssessment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StudentAssessmentLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected User $student;
    protected Course $course;
    protected StudentAssessment $assessment;

    /** @var array<int, CourseQuestion> */
    protected array $questions = [];

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'student']);
        Role::firstOrCreate(['name' => 'teacher']);

        $teacher = User::factory()->create();
        $teacher->assignRole('teacher');

        $category = Category::create(['name' => 'Kimia', 'slug' => 'kimia']);

        $this->course = Course::create([
            'name' => 'Ujian Kimia',
            'slug' => 'ujian-kimia',
            'category_id' => $category->id,
            'teacher_id' => $teacher->id,
            'cover' => 'course_covers/default.png',
            'about' => 'Ujian deskripsi',
        ]);

        // Four questions; the correct answer of each is "A".
        foreach (range(1, 4) as $number) {
            $question = CourseQuestion::create(['question' => "Soal {$number}", 'course_id' => $this->course->id]);
            CourseAnswer::create(['answer' => 'A', 'is_correct' => true, 'course_question_id' => $question->id]);
            CourseAnswer::create(['answer' => 'B', 'is_correct' => false, 'course_question_id' => $question->id]);
            $this->questions[] = $question;
        }

        $this->student = User::factory()->create();
        $this->student->assignRole('student');
        $this->course->students()->attach($this->student->id);

        $this->assessment = StudentAssessment::create([
            'user_id' => $this->student->id,
            'course_id' => $this->course->id,
            'started_at' => now(),
        ]);
    }

    private function finish(array $answers, string $reason = StudentAssessment::REASON_NORMAL)
    {
        return $this->actingAs($this->student)->post(route('dashboard.learning.finish', $this->assessment->id), [
            'answers' => $answers,
            'violations_count' => 0,
            'submitted_reason' => $reason,
        ]);
    }

    public function test_score_is_the_percentage_of_correct_answers(): void
    {
        [$q1, $q2, $q3] = $this->questions;

        $this->finish([$q1->id => 'A', $q2->id => 'A', $q3->id => 'B']);

        // 2 of 4 correct
        $this->assertSame(50, (int) $this->assessment->fresh()->score);
    }

    public function test_a_finished_assessment_cannot_be_submitted_again(): void
    {
        [$q1] = $this->questions;
        $this->finish([$q1->id => 'A']);
        $first = $this->assessment->fresh();

        $this->finish(
            collect($this->questions)->mapWithKeys(fn ($q) => [$q->id => 'A'])->all(),
            StudentAssessment::REASON_TIMEOUT
        )->assertRedirect(route('dashboard.learning.report', $this->assessment->id));

        $second = $this->assessment->fresh();
        $this->assertSame((int) $first->score, (int) $second->score);
        $this->assertSame(StudentAssessment::REASON_NORMAL, $second->submitted_reason);
    }

    public function test_reopening_a_finished_assessment_shows_the_result_without_changing_it(): void
    {
        $this->finish([]);
        $finishedAt = $this->assessment->fresh()->finished_at;

        $this->travel(5)->minutes();

        $this->actingAs($this->student)
            ->get(route('dashboard.learning.course', ['courseId' => $this->course->id, 'assessmentId' => $this->assessment->id]))
            ->assertRedirect(route('dashboard.learning.report', $this->assessment->id));

        $assessment = $this->assessment->fresh();
        $this->assertSame(StudentAssessment::REASON_NORMAL, $assessment->submitted_reason);
        $this->assertSame((string) $finishedAt, (string) $assessment->finished_at);
    }

    public function test_answers_are_autosaved_and_restored_on_the_exam_page(): void
    {
        [$q1] = $this->questions;

        $this->actingAs($this->student)
            ->postJson(route('dashboard.learning.answer', [$this->assessment->id, $q1->id]), ['answer' => 'A'])
            ->assertOk()
            ->assertJson(['saved' => true]);

        $this->actingAs($this->student)
            ->get(route('dashboard.learning.course', ['courseId' => $this->course->id, 'assessmentId' => $this->assessment->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Student/Assessment/Take')
                ->where("savedAnswers.{$q1->id}", 'A')
                ->has('deadline')
                ->has('serverTime'));
    }

    public function test_autosave_is_rejected_once_the_assessment_is_finished(): void
    {
        [$q1] = $this->questions;
        $this->finish([]);

        $this->actingAs($this->student)
            ->postJson(route('dashboard.learning.answer', [$this->assessment->id, $q1->id]), ['answer' => 'A'])
            ->assertStatus(409);
    }

    public function test_the_exam_lasts_ninety_minutes(): void
    {
        $examUrl = route('dashboard.learning.course', ['courseId' => $this->course->id, 'assessmentId' => $this->assessment->id]);

        $this->travel(StudentAssessment::EXAM_DURATION_MINUTES - 1)->minutes();
        $this->actingAs($this->student)->get($examUrl)->assertOk();

        $this->travel(1)->minutes();
        $this->travel(StudentAssessment::SUBMISSION_GRACE_SECONDS + 1)->seconds();
        $this->actingAs($this->student)->get($examUrl)
            ->assertRedirect(route('dashboard.learning.report', $this->assessment->id));

        $this->assertSame(StudentAssessment::REASON_TIMEOUT, $this->assessment->fresh()->submitted_reason);
    }

    public function test_answers_saved_in_time_still_count_when_the_final_submission_is_late(): void
    {
        [$q1, $q2] = $this->questions;

        $this->actingAs($this->student)
            ->postJson(route('dashboard.learning.answer', [$this->assessment->id, $q1->id]), ['answer' => 'A'])
            ->assertOk();

        $this->travel(StudentAssessment::EXAM_DURATION_MINUTES)->minutes();
        $this->travel(StudentAssessment::SUBMISSION_GRACE_SECONDS + 1)->seconds();

        // The late payload is ignored; the autosaved answer still counts (1 of 4).
        $this->finish([$q1->id => 'A', $q2->id => 'A'], StudentAssessment::REASON_TIMEOUT);

        $this->assertSame(25, (int) $this->assessment->fresh()->score);
    }
}
