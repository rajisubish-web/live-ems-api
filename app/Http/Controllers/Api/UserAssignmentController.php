<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;

/**
 * ────────────────────────────────────────────────────────────────────────
 * UserAssignmentController
 *
 * New controller — separate from the existing "manage users / create
 * employee" controller — dedicated to:
 *   1. Checking whether an email already belongs to an existing employee
 *      (GET  /api/check-email)
 *   2. Adding that SAME existing employee to a new Company/Branch/
 *      Department, without creating a duplicate user row
 *      (POST /api/employee-assignments)
 *   3. Listing all assignments (departments/branches) a given employee
 *      currently belongs to (GET /api/employee-assignments/{userId})
 *
 * Depends on the `user_department_assignments` table:
 *
 *   CREATE TABLE `user_department_assignments` (
 *     `id`              BIGINT NOT NULL AUTO_INCREMENT,
 *     `users_id`        BIGINT NOT NULL,
 *     `company_id`      BIGINT DEFAULT NULL,
 *     `branch_id`       BIGINT DEFAULT NULL,
 *     `department_id`   BIGINT DEFAULT NULL,
 *     `department_name` VARCHAR(191) DEFAULT NULL,
 *     `user_types_id`   INT DEFAULT NULL,
 *     `is_primary`      TINYINT(1) NOT NULL DEFAULT 0,
 *     `created_at`      TIMESTAMP NULL DEFAULT NULL,
 *     `updated_at`      TIMESTAMP NULL DEFAULT NULL,
 *     PRIMARY KEY (`id`),
 *     KEY `idx_users_id` (`users_id`),
 *     KEY `idx_department_id` (`department_id`),
 *     KEY `idx_branch_id` (`branch_id`),
 *     KEY `idx_company_id` (`company_id`),
 *     UNIQUE KEY `uniq_user_dept_branch` (`users_id`,`department_id`,`branch_id`),
 *     CONSTRAINT `fk_uda_user`
 *       FOREIGN KEY (`users_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
 *   ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
 *
 * Register routes (routes/api.php), inside your existing auth:sanctum /
 * auth:api middleware group:
 *
 *   use App\Http\Controllers\Api\UserAssignmentController;
 *
 *   Route::get('/check-email',                 [UserAssignmentController::class, 'checkEmailExists']);
 *   Route::post('/employee-assignments',        [UserAssignmentController::class, 'storeAssignment']);
 *   Route::get('/employee-assignments/{userId}',[UserAssignmentController::class, 'listAssignments']);
 * ────────────────────────────────────────────────────────────────────────
 */
class UserAssignmentController extends Controller
{
    /**
     * GET /api/check-email?email=someone@example.com
     *
     * Returns whether a user with this email already exists, and — if so —
     * that user's basic info plus every department/branch they are
     * currently assigned to (their "primary" row from `users` table itself
     * counts as one assignment too).
     */
    public function checkEmailExists(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'exists'  => false,
                'message' => $validator->errors()->first(),
            ], 422);
        }

        $email = trim($request->query('email'));

        $user = DB::table('users')
            ->where('email', $email)
            ->select([
                'id', 'username', 'email', 'gender', 'user_types_id',
                'department_id', 'company_id', 'branch_id',
                'alternative_mobile', 'bank_name', 'account_number', 'ifsc_code',
            ])
            ->first();

        if (!$user) {
            return response()->json(['exists' => false]);
        }

        // Primary department (straight from users table)
        $primaryDept = null;
        if ($user->department_id) {
            $primaryDept = DB::table('department')
                ->where('id', $user->department_id)
                ->select('id as department_id', 'department_name', 'branch_id', 'company_id')
                ->first();
        }

        // Extra departments (from the assignments table)
        $extraAssignments = DB::table('user_department_assignments')
            ->where('users_id', $user->id)
            ->select('company_id', 'branch_id', 'department_id', 'department_name', 'user_types_id')
            ->get();

        $allAssignments = collect();
        if ($primaryDept) {
            $allAssignments->push([
                'company_id'      => $primaryDept->company_id,
                'branch_id'       => $primaryDept->branch_id,
                'department_id'   => $primaryDept->department_id,
                'department_name' => $primaryDept->department_name,
                'user_types_id'   => $user->user_types_id,
                'is_primary'      => true,
            ]);
        }
        foreach ($extraAssignments as $a) {
            $allAssignments->push([
                'company_id'      => $a->company_id,
                'branch_id'       => $a->branch_id,
                'department_id'   => $a->department_id,
                'department_name' => $a->department_name,
                'user_types_id'   => $a->user_types_id,
                'is_primary'      => false,
            ]);
        }

        return response()->json([
            'exists'      => true,
            'user'        => $user,
            'assignments' => $allAssignments->values(),
        ]);
    }

    /**
     * POST /api/employee-assignments
     * Body: {
     *   existing_user_id, company_id, branch_id, department_name, user_types_id
     * }
     *
     * Adds an EXISTING employee to a new department/branch without
     * creating a duplicate `users` row. Blocks duplicate assignment to
     * the exact same department+branch.
     */
    public function storeAssignment(Request $request)
    {
        $authUser = Auth::user();
        if (!$authUser) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'existing_user_id' => 'required|integer|exists:users,id',
            'branch_id'        => 'required|integer|exists:branch,id',
            'department_name'  => 'required|string',
            'user_types_id'    => 'required|integer|exists:user_types,id',
            'company_id'       => 'nullable|integer|exists:company,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $existingUserId = $request->input('existing_user_id');
        $branchId       = $request->input('branch_id');
        $companyId      = $request->input('company_id');
        $departmentName = $request->input('department_name');
        $userTypesId    = $request->input('user_types_id');

        // Resolve department_id from department_name + branch_id
        $department = DB::table('department')
            ->where('department_name', $departmentName)
            ->where('branch_id', $branchId)
            ->select('id', 'company_id')
            ->first();

        if (!$department) {
            return response()->json(['message' => 'Selected department was not found for this branch.'], 422);
        }

        $departmentId = $department->id;
        if (!$companyId) {
            $companyId = $department->company_id;
        }

        // Prevent duplicate: same user already primary in this exact dept/branch
        $isAlreadyPrimary = DB::table('users')
            ->where('id', $existingUserId)
            ->where('department_id', $departmentId)
            ->where('branch_id', $branchId)
            ->exists();

        if ($isAlreadyPrimary) {
            return response()->json(['message' => 'This employee is already registered in this department.'], 422);
        }

        // Prevent duplicate: already has this assignment row
        $alreadyAssigned = DB::table('user_department_assignments')
            ->where('users_id', $existingUserId)
            ->where('department_id', $departmentId)
            ->where('branch_id', $branchId)
            ->exists();

        if ($alreadyAssigned) {
            return response()->json(['message' => 'This employee is already added to this department.'], 422);
        }

        $assignmentId = DB::table('user_department_assignments')->insertGetId([
            'users_id'        => $existingUserId,
            'company_id'      => $companyId,
            'branch_id'       => $branchId,
            'department_id'   => $departmentId,
            'department_name' => $departmentName,
            'user_types_id'   => $userTypesId,
            'is_primary'      => 0,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        $user = DB::table('users')->where('id', $existingUserId)->first();

        return response()->json([
            'message'       => 'Employee added to new department successfully.',
            'assignment_id' => $assignmentId,
            'user'          => $user,
        ]);
    }

    /**
     * GET /api/employee-assignments/{userId}
     * Lists every department/branch a given employee is attached to
     * (primary + all extra assignments). Handy for the Employees list
     * page to show "3 departments" etc.
     */
    public function listAssignments($userId)
    {
        $user = DB::table('users')->where('id', $userId)->first();
        if (!$user) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        $assignments = DB::table('user_department_assignments')
            ->where('users_id', $userId)
            ->select('id', 'company_id', 'branch_id', 'department_id', 'department_name', 'user_types_id', 'is_primary', 'created_at')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'user'        => $user,
            'assignments' => $assignments,
        ]);
    }

    /**
     * DELETE /api/employee-assignments/{id}
     * Removes one extra department assignment (does not touch the
     * user's primary record in `users`).
     */
    public function destroyAssignment($id)
    {
        $deleted = DB::table('user_department_assignments')->where('id', $id)->delete();

        if (!$deleted) {
            return response()->json(['message' => 'Assignment not found.'], 404);
        }

        return response()->json(['message' => 'Assignment removed.']);
    }
}
