<?php

namespace App\Http\Controllers\Treasury;

use App\Http\Controllers\Controller;
use App\Http\Requests\Treasury\SaveExpenseCategoryRequest;
use App\Http\Resources\Treasury\ExpenseCategoryResource;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Master kategori beban (T3B-PR1, #1036). URL publik memakai `ulid` (Rule 10).
 */
class ExpenseCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $categories = ExpenseCategory::query()
            ->with('defaultAccount:id,code,name')
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('code', 'like', $term)
                ->orWhere('name', 'like', $term)))
            ->orderBy('code')
            ->paginate($perPage);

        return ExpenseCategoryResource::collection($categories)->response();
    }

    public function show(ExpenseCategory $expenseCategory): JsonResponse
    {
        return $this->present($expenseCategory);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(SaveExpenseCategoryRequest::rulesFor(isCreate: true));

        $category = ExpenseCategory::query()->create($validated);

        return $this->present($category, 201);
    }

    public function update(Request $request, ExpenseCategory $expenseCategory): JsonResponse
    {
        $validated = $request->validate(SaveExpenseCategoryRequest::rulesFor(isCreate: false));
        unset($validated['code']);

        $expenseCategory->update($validated);

        return $this->present($expenseCategory);
    }

    public function destroy(ExpenseCategory $expenseCategory): JsonResponse
    {
        return $this->destroyModel($expenseCategory);
    }

    private function present(ExpenseCategory $category, int $status = 200): JsonResponse
    {
        $category->load('defaultAccount:id,code,name');

        return (new ExpenseCategoryResource($category))->response()->setStatusCode($status);
    }
}
