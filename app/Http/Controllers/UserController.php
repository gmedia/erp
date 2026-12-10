<?php

namespace App\Http\Controllers;

use App\Actions\Users\SyncUserForEmployeeAction;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Http\Resources\Users\UserResource;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Controller for user management operations.
 *
 * Handles user creation, updates, and linking users to employees.
 */
class UserController extends Controller
{
    /**
     * Get users for API dropdowns
     */
    public function apiIndex(Request $request): JsonResponse
    {
        $query = User::query();

        $id = $request->query('id');

        if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
            $query->whereKey((int) $id);
        }

        if ($request->has('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        // Return formatted for AsyncSelectField expect { id, ulid, name }
        $users = $query->limit(50)->get(['id', 'ulid', 'name']);

        return response()->json([
            'data' => $users,
        ]);
    }

    /**
     * Paginated user list for the users management table.
     *
     * Each row includes the linked employee (if any) so the UI can show
     * which employee a user account belongs to.
     */
    public function apiTable(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        $query = User::query()->with('employee:id,ulid,name,user_id');

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->orderBy('name')->orderBy('id')->paginate($perPage);

        return UserResource::collection($users)->response();
    }

    /**
     * Get a single user for API dropdowns
     */
    public function apiShow(User $user): JsonResponse
    {
        return response()->json([
            'data' => [
                'id' => $user->id,
                'ulid' => $user->ulid,
                'name' => $user->name,
            ],
        ]);
    }

    /**
     * Get user data for an employee.
     *
     * Returns the user linked to the employee, or null if no user is linked.
     * Also includes basic employee information for display purposes.
     */
    public function getUserByEmployee(Employee $employee): JsonResponse
    {
        $user = $employee->user;

        return response()->json([
            'user' => $user ? new UserResource($user) : null,
            'employee' => [
                'name' => $employee->name,
                'email' => $employee->email,
            ],
        ]);
    }

    /**
     * Create or update user for an employee.
     *
     * If the employee already has a linked user, updates the existing user.
     * If no user is linked, creates a new user and links it to the employee.
     */
    public function updateUser(UpdateUserRequest $request, Employee $employee): JsonResponse
    {
        $user = (new SyncUserForEmployeeAction)->execute($employee, $request->validated());

        return response()->json([
            'message' => __('user_api.updated'),
            'user' => new UserResource($user),
        ]);
    }
}
