<?php

namespace App\Http\Controllers\TourismOffice;

use App\Http\Controllers\Controller;
use App\Models\BusinessCategory;
use App\Models\RequiredDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TourismOfficeDocumentController extends Controller
{
    public function indexCategories(): JsonResponse
    {
        $categories = BusinessCategory::with(['requiredDocuments' => function ($q) {
            $q->orderBy('sort_order');
        }])->orderBy('name')->get();

        return $this->successResponse($categories);
    }

    public function showCategory(int $id): JsonResponse
    {
        $category = BusinessCategory::with(['requiredDocuments' => function ($q) {
            $q->orderBy('sort_order');
        }])->findOrFail($id);

        return $this->successResponse($category);
    }

    /**
     * Every required document type, grouped by category. Document types belong
     * to one business category (required_documents.business_category_id since
     * the 2026-07-23 restructure); there is no global document catalogue.
     */
    public function indexDocuments(): JsonResponse
    {
        $documents = RequiredDocument::with('category:id,name')
            ->orderBy('business_category_id')
            ->orderBy('sort_order')
            ->orderBy('document_name')
            ->get();

        return $this->successResponse($documents);
    }

    public function storeDocument(Request $request): JsonResponse
    {
        $request->validate(['business_category_id' => ['required', 'integer', 'exists:business_categories,id']]);

        return $this->addCategoryDocument($request, (int) $request->input('business_category_id'));
    }

    public function updateDocument(Request $request, int $id): JsonResponse
    {
        $document = RequiredDocument::findOrFail($id);

        $validated = $request->validate($this->documentRules(partial: true));

        $document->update($validated);

        return $this->successResponse($document->fresh('category'), 'Document type updated.');
    }

    public function destroyDocument(int $id): JsonResponse
    {
        $document = RequiredDocument::findOrFail($id);

        if ($refusal = $this->refuseDeleteWithUploads($document)) {
            return $refusal;
        }

        $document->delete();

        return $this->successResponse(null, 'Document type deleted.');
    }

    public function addCategoryDocument(Request $request, int $categoryId): JsonResponse
    {
        $category = BusinessCategory::findOrFail($categoryId);

        $validated = $request->validate($this->documentRules(partial: false));

        $code = $validated['document_code'] ?? null;
        $code = Str::slug((string) ($code ?: $validated['document_name']), '_');
        if (RequiredDocument::where('business_category_id', $categoryId)->where('document_code', $code)->exists()) {
            return $this->errorResponse('This category already has a document with that code.', 422);
        }

        RequiredDocument::create([
            'business_category_id' => $categoryId,
            'document_name' => $validated['document_name'],
            'document_code' => $code,
            'is_required' => $validated['is_required'] ?? true,
            'has_expiration' => $validated['has_expiration'] ?? false,
            'validity_period' => $validated['validity_period'] ?? null,
            'description' => $validated['description'] ?? null,
            'required_fields' => $validated['required_fields'] ?? ['document_number', 'issue_date', 'expiration_date'],
            'sort_order' => $validated['sort_order']
                ?? ((int) RequiredDocument::where('business_category_id', $categoryId)->max('sort_order') + 1),
            'is_active' => $validated['is_active'] ?? true,
        ]);

        return $this->successResponse(
            $category->load('requiredDocuments'),
            'Document added to category.',
            201
        );
    }

    public function updateCategoryDocument(Request $request, int $categoryId, int $documentId): JsonResponse
    {
        $document = RequiredDocument::where('business_category_id', $categoryId)
            ->where('id', $documentId)
            ->first();

        if (!$document) {
            return $this->errorResponse('Document not found in this category.', 404);
        }

        $validated = $request->validate([
            'document_name' => 'sometimes|required|string|max:255',
            'is_required' => 'nullable|boolean',
            'has_expiration' => 'nullable|boolean',
            'validity_period' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:1000',
            'required_fields' => 'nullable|array',
            'sort_order' => 'nullable|integer|min:0',
            'is_active' => 'nullable|boolean',
        ]);

        $document->update($validated);

        $category = BusinessCategory::with(['requiredDocuments' => function ($q) {
            $q->orderBy('sort_order');
        }])->findOrFail($categoryId);

        return $this->successResponse($category, 'Category document updated.');
    }

    public function removeCategoryDocument(int $categoryId, int $documentId): JsonResponse
    {
        $document = RequiredDocument::where('business_category_id', $categoryId)
            ->where('id', $documentId)
            ->first();

        if (!$document) {
            return $this->errorResponse('Document not found in this category.', 404);
        }

        if ($refusal = $this->refuseDeleteWithUploads($document)) {
            return $refusal;
        }

        $document->delete();

        $category = BusinessCategory::with(['requiredDocuments' => function ($q) {
            $q->orderBy('sort_order');
        }])->findOrFail($categoryId);

        return $this->successResponse($category, 'Document removed from category.');
    }

    /** @return array<string, array<int, string>> */
    private function documentRules(bool $partial): array
    {
        $name = $partial ? ['sometimes', 'required', 'string', 'max:255'] : ['required', 'string', 'max:255'];

        return [
            'document_name' => $name,
            'document_code' => ['nullable', 'string', 'max:255'],
            'is_required' => ['nullable', 'boolean'],
            'has_expiration' => ['nullable', 'boolean'],
            'validity_period' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'required_fields' => ['nullable', 'array'],
            'required_fields.*' => ['string', 'max:64'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * business_document_uploads.required_document_id cascades on delete, so
     * deleting a document type that owners already uploaded would delete their
     * uploaded documents. Refuse; the type can be deactivated instead.
     */
    private function refuseDeleteWithUploads(RequiredDocument $document): ?JsonResponse
    {
        $uploads = DB::table('business_document_uploads')->where('required_document_id', $document->id)->count();
        if ($uploads === 0) {
            return null;
        }

        return $this->errorResponse(
            "Businesses have already uploaded {$uploads} file(s) for \"{$document->document_name}\". Deactivate it instead of deleting it.",
            422
        );
    }
}
