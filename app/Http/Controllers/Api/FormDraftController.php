<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\FormDraftRequest;
use App\Models\FormDraft;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FormDraftController extends Controller
{
    /**
     * Never stored or returned in a draft: passwords and one-time codes. The
     * frontend strips them too; this is the server-side backstop.
     */
    public const SENSITIVE_FIELDS = [
        'password',
        'password_confirmation',
        'current_password',
        'new_password',
        'new_password_confirmation',
        'otp',
        'otp_code',
    ];

    public static function withoutSensitiveFields(mixed $fields): mixed
    {
        return is_array($fields) ? array_diff_key($fields, array_flip(self::SENSITIVE_FIELDS)) : $fields;
    }

    public function index(Request $request): JsonResponse
    {
        $drafts = FormDraft::where('user_id', $request->user()->id)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderBy('updated_at', 'desc')
            ->get(['id', 'draft_key', 'form_id', 'version', 'updated_at']);

        return $this->successResponse($drafts);
    }

    public function show(Request $request, string $draftKey): JsonResponse
    {
        $draft = FormDraft::where('user_id', $request->user()->id)
            ->where('draft_key', $draftKey)
            ->first();

        if (!$draft) {
            return $this->successResponse(null);
        }

        if ($draft->expires_at && $draft->expires_at->isPast()) {
            $draft->delete();
            return $this->notFoundResponse('Draft has expired');
        }

        $draft->fields = self::withoutSensitiveFields($draft->fields);

        return $this->successResponse($draft);
    }

    public function store(FormDraftRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $draft = FormDraft::updateOrCreate(
            [
                'user_id' => $request->user()->id,
                'draft_key' => $validated['draft_key'],
            ],
            [
                'form_id' => $validated['form_id'],
                'fields' => self::withoutSensitiveFields($validated['fields']),
                'ui_state' => $validated['ui_state'] ?? null,
                'version' => $validated['version'] ?? 1,
                'expires_at' => $validated['expires_at'] ?? null,
            ]
        );

        return $this->successResponse($draft, 'Draft saved');
    }

    public function destroy(Request $request, string $draftKey): JsonResponse
    {
        $deleted = FormDraft::where('user_id', $request->user()->id)
            ->where('draft_key', $draftKey)
            ->delete();

        if (!$deleted) {
            return $this->notFoundResponse('Draft not found');
        }

        return $this->noContentResponse('Draft deleted');
    }
}
