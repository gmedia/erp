<?php

namespace App\Http\Controllers\Assistant;

use App\Http\Controllers\Assistant\Concerns\AuthorizesAssistantAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Assistant\StoreAssistantFeedbackRequest;
use App\Models\AssistantFeedback;
use App\Models\AssistantMessage;
use Illuminate\Http\JsonResponse;

class AssistantFeedbackController extends Controller
{
    use AuthorizesAssistantAccess;

    public function store(StoreAssistantFeedbackRequest $request, AssistantMessage $message): JsonResponse
    {
        $this->authorizeAssistantMessage($message);

        $feedback = AssistantFeedback::query()->updateOrCreate(
            ['message_id' => $message->getKey(), 'user_id' => $request->user()->id],
            [
                'rating' => (int) $request->validated('rating'),
                'comment' => $request->validated('comment'),
            ],
        );

        return response()->json([
            'message_ulid' => $message->ulid,
            'rating' => $feedback->rating,
            'comment' => $feedback->comment,
        ]);
    }
}
