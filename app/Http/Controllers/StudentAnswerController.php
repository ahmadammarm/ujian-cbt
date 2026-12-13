<?php

namespace App\Http\Controllers;

use App\Exceptions\AssessmentClosedException;
use App\Http\Requests\Student\StoreStudentAnswerRequest;
use App\Models\CourseQuestion;
use App\Models\StudentAssessment;
use App\Services\AssessmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class StudentAnswerController extends Controller
{
    public function __construct(
        protected AssessmentService $assessmentService
    ) {}

    /**
     * Autosave one answer while the student works, so progress survives a lost device or cleared storage.
     */
    public function store(StoreStudentAnswerRequest $request, $assessmentId, $questionId): JsonResponse
    {
        $assessment = StudentAssessment::findOrFail($assessmentId);
        $question = CourseQuestion::findOrFail($questionId);

        if ($assessment->user_id !== Auth::id()) {
            abort(403, 'Unauthorized action.');
        }

        if ($question->course_id !== $assessment->course_id) {
            abort(400, 'Invalid question for this assessment.');
        }

        try {
            $this->assessmentService->saveAnswer($assessment, $question, $request->validated('answer'));
        } catch (AssessmentClosedException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['saved' => true]);
    }
}
