<?php

namespace App\Services;

use App\Exceptions\AssessmentClosedException;
use App\Models\Course;
use App\Models\CourseQuestion;
use App\Models\StudentAnswer;
use App\Models\StudentAssessment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AssessmentService
{
    /**
     * Divisor used when a course has no questions, so an empty course never divides by zero.
     */
    public const EMPTY_COURSE_QUESTION_COUNT = 50;

    /**
     * Start a new assessment attempt.
     */
    public function startAttempt(Course $course, User $user): StudentAssessment
    {
        return StudentAssessment::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'started_at' => now(),
        ]);
    }

    /**
     * Save a single answer while the attempt is still open.
     *
     * @throws AssessmentClosedException when the attempt is finished or its time is up
     */
    public function saveAnswer(StudentAssessment $assessment, CourseQuestion $question, string $answerText): StudentAnswer
    {
        if (! $this->acceptsAnswers($assessment)) {
            throw new AssessmentClosedException('This assessment no longer accepts answers.');
        }

        return $this->storeAnswer($assessment, $question->id, $answerText);
    }

    /**
     * Answers already saved on the server, keyed by question id, so the exam page can
     * restore them on another device or after the browser storage was cleared.
     *
     * @return array<int, string>
     */
    public function savedAnswers(StudentAssessment $assessment): array
    {
        return StudentAnswer::where('student_assessment_id', $assessment->id)
            ->pluck('answer', 'course_question_id')
            ->all();
    }

    /**
     * Record a new violation occurrence. A finished attempt keeps its final count.
     */
    public function recordViolation(StudentAssessment $assessment): int
    {
        if (! $this->isFinished($assessment)) {
            $assessment->increment('violations_count');
        }

        return (int) $assessment->fresh()->violations_count;
    }

    /**
     * Save the submitted answers, calculate the score and close the attempt.
     *
     * Finishing is idempotent: an attempt that is already finished is returned unchanged,
     * so a second submission can never overwrite the score or the reason.
     */
    public function finishAttempt(
        StudentAssessment $assessment,
        array $answersData,
        int $violationsCount = 0,
        string $submittedReason = StudentAssessment::REASON_NORMAL
    ): StudentAssessment {
        return DB::transaction(function () use ($assessment, $answersData, $violationsCount, $submittedReason) {
            // Lock the row so two submissions arriving together cannot both finish the attempt.
            $assessment = StudentAssessment::whereKey($assessment->id)->lockForUpdate()->firstOrFail();

            if ($this->isFinished($assessment)) {
                return $assessment;
            }

            // Answers sent after the grace period are ignored; the ones saved in time still count.
            if ($this->acceptsAnswers($assessment)) {
                $courseQuestionIds = CourseQuestion::where('course_id', $assessment->course_id)->pluck('id')->all();

                foreach ($answersData as $questionId => $answerText) {
                    if (in_array((int) $questionId, $courseQuestionIds, true) && is_string($answerText) && $answerText !== '') {
                        $this->storeAnswer($assessment, (int) $questionId, $answerText);
                    }
                }
            }

            $assessment->update([
                'score' => $this->calculateScore($assessment),
                'violations_count' => max((int) $assessment->violations_count, $violationsCount),
                'submitted_reason' => $submittedReason,
                'finished_at' => now(),
            ]);

            return $assessment;
        });
    }

    /**
     * Percentage of questions answered correctly, using the same two queries
     * however many questions the course has.
     */
    public function calculateScore(StudentAssessment $assessment): int
    {
        $questions = CourseQuestion::where('course_id', $assessment->course_id)
            ->with(['answers' => fn ($query) => $query->where('is_correct', true)])
            ->get();

        $totalQuestions = $questions->count() > 0 ? $questions->count() : self::EMPTY_COURSE_QUESTION_COUNT;
        $studentAnswers = $this->savedAnswers($assessment);

        $correctAnswersCount = $questions->filter(function (CourseQuestion $question) use ($studentAnswers) {
            $correctAnswer = $question->answers->first();

            return $correctAnswer !== null
                && ($studentAnswers[$question->id] ?? null) === $correctAnswer->answer;
        })->count();

        return (int) round(($correctAnswersCount / $totalQuestions) * 100);
    }

    /**
     * The moment the attempt's time runs out.
     */
    public function deadline(StudentAssessment $assessment): Carbon
    {
        return Carbon::parse($assessment->started_at)->addMinutes(StudentAssessment::EXAM_DURATION_MINUTES);
    }

    public function isFinished(StudentAssessment $assessment): bool
    {
        return $assessment->finished_at !== null;
    }

    /**
     * Whether the time and the submission grace period are both over.
     */
    public function isTimeUp(StudentAssessment $assessment): bool
    {
        if (! $assessment->started_at) {
            return false;
        }

        return $this->deadline($assessment)
            ->addSeconds(StudentAssessment::SUBMISSION_GRACE_SECONDS)
            ->isPast();
    }

    private function acceptsAnswers(StudentAssessment $assessment): bool
    {
        return ! $this->isFinished($assessment) && ! $this->isTimeUp($assessment);
    }

    private function storeAnswer(StudentAssessment $assessment, int $questionId, string $answerText): StudentAnswer
    {
        return StudentAnswer::updateOrCreate(
            [
                'student_assessment_id' => $assessment->id,
                'course_question_id' => $questionId,
            ],
            [
                'user_id' => $assessment->user_id,
                'answer' => $answerText,
            ]
        );
    }
}
