<?php

namespace App\Http\Controllers\Api;

use App\Filament\Actions\ApproveUserAction;
use App\Filament\Actions\RejectUserAction;
use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Services\RoleAssignment;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The PWA's Users screen: everyone's accounts, approving or rejecting the new ones and changing
 * someone's volunteer type (roles.volunteer_type). Only for `view_any_user` (routes/api.php):
 * `view_owned_user` is not enough. Who may decide and give which role are the admin panel's rules
 * (ApproveUserAction, RejectUserAction, RoleAssignment).
 */
class UserApprovalController extends Controller
{
    /** How the app names an account's state => [approved, active]. */
    private const STATUSES = [
        'pending' => [false, true],
        'approved' => [true, true],
        'rejected' => [false, false],
        'inactive' => [true, false],
    ];

    /** `search` (name or email), `status`, `role` (a volunteer type's id, or "none"), `page`, `per_page`. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(array_keys(self::STATUSES))],
            'role' => ['nullable', 'string', 'regex:/^(none|\d{1,18})$/'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $types = Role::volunteerTypes()->orderBy('name')->get();
        $typeIds = $types->modelKeys();
        $status = $data['status'] ?? null;
        $role = $data['role'] ?? null;
        $search = trim((string) ($data['search'] ?? ''));

        $users = User::query()
            ->with('roles')
            ->when($status, fn(Builder $query) => $this->whereStatus($query, $status))
            ->when($search !== '', function (Builder $query) use ($search) {
                // what was typed, literally: % and _ are not wildcards ("!" escapes them)
                $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
                $query->where(fn(Builder $either) => $either
                    ->whereRaw("name LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", [$like]));
            })
            ->when($role === 'none', fn(Builder $query) => $query
                ->whereDoesntHave('roles', fn(Builder $roles) => $roles->whereKey($typeIds)))
            ->when($role !== null && $role !== 'none', fn(Builder $query) => $query
                ->whereHas('roles', fn(Builder $roles) => $roles->whereKey(array_intersect($typeIds, [(int) $role]))))
            // the ones waiting come first, the longest wait on top; then everyone by name
            ->orderByRaw('CASE WHEN approved_at IS NULL AND status = 1 THEN 0 ELSE 1 END')
            ->orderByRaw('CASE WHEN approved_at IS NULL AND status = 1 THEN created_at END')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate((int) ($data['per_page'] ?? 30));

        return response()->json([
            'data' => collect($users->items())->map(fn(User $user) => $this->present($user))->values(),
            'total' => $users->total(),
            'next_page' => $users->hasMorePages() ? $users->currentPage() + 1 : null,
            // everyone waiting, whatever the filters: the counter in the menu and on the tab
            'pending' => $this->whereStatus(User::query(), 'pending')->count(),
            'volunteer_types' => $types->map(fn(Role $type) => ['id' => $type->id, 'name' => $type->name])->values(),
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->detail($request, User::query()->findOrFail($id));
    }

    /** Approves the account with one volunteer type (`role_id`); the person is told. */
    public function approve(Request $request, int $id): JsonResponse
    {
        $roleId = $this->roleId($request);

        return $this->decide($request, $id, __('User approved successfully'),
            fn(User $user, User $actor) => array_key_exists($roleId, RoleAssignment::volunteerOptions($actor))
                && ApproveUserAction::approve($user, [$roleId], $actor));
    }

    /** Rejects the account: deactivated, nobody is told. Undone in the admin panel only. */
    public function reject(Request $request, int $id): JsonResponse
    {
        return $this->decide($request, $id, __('User rejected'),
            fn(User $user, User $actor) => RejectUserAction::reject($user, $actor));
    }

    /** Changes an approved person's volunteer type (`role_id`); their other roles stay. */
    public function volunteerType(Request $request, int $id): JsonResponse
    {
        $roleId = $this->roleId($request);
        $actor = $request->user();

        $changed = DB::transaction(function () use ($id, $actor, $roleId) {
            $user = User::query()->lockForUpdate()->findOrFail($id);

            return $user->approved_at !== null && RoleAssignment::setVolunteerType($actor, $user, $roleId);
        });

        return $changed
            ? $this->detail($request, User::query()->findOrFail($id), __('Volunteer type changed.'))
            : response()->json(['message' => __('You may not change this user\'s volunteer type.')], 403);
    }

    private function roleId(Request $request): int
    {
        return (int) $request->validate(['role_id' => ['required', 'integer']])['role_id'];
    }

    /**
     * One decision at a time on an account: when two people decide at once, the second is told it
     * was already decided instead of overruling the first.
     *
     * @param  Closure(User, User): bool  $decision  the account and who decides
     */
    private function decide(Request $request, int $id, string $done, Closure $decision): JsonResponse
    {
        $actor = $request->user();

        [$waiting, $decided] = DB::transaction(function () use ($id, $actor, $decision) {
            $user = User::query()->lockForUpdate()->findOrFail($id);
            $waiting = RejectUserAction::isPending($user);

            return [$waiting, $waiting && $decision($user, $actor)];
        });

        if (! $waiting) {
            return response()->json(['message' => __('This account was already decided.'), 'code' => 'already_decided'], 409);
        }

        return $decided
            ? $this->detail($request, User::query()->findOrFail($id), $done)
            : response()->json(['message' => __('You may not decide on this user or give this role.')], 403);
    }

    private function whereStatus(Builder $query, string $status): Builder
    {
        [$approved, $active] = self::STATUSES[$status];

        return ($approved ? $query->whereNotNull('approved_at') : $query->whereNull('approved_at'))
            ->where('status', $active);
    }

    /** A row of the list. */
    private function present(User $user): array
    {
        $avatar = $user->getFilamentAvatarUrl();

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            // an unconfirmed email may not belong to whoever registered it
            'email_verified' => $user->hasVerifiedEmail(),
            'avatar_url' => $avatar ? asset($avatar) : null,
            'status' => array_search([$user->approved_at !== null, (bool) $user->status], self::STATUSES, true),
            'volunteer_types' => $user->roles->where('volunteer_type', true)->sortBy('name')
                ->map(fn(Role $role) => ['id' => $role->id, 'name' => $role->name])->values(),
            'created_at' => $user->created_at,
        ];
    }

    /** The person's page: the rest of their account, and what the signed-in user may do with it. */
    private function detail(Request $request, User $user, ?string $message = null): JsonResponse
    {
        $actor = $request->user();
        $options = RoleAssignment::volunteerOptions($actor);
        $mayDecide = RejectUserAction::isPending($user) && RoleAssignment::mayApprove($actor, $user);
        $mayGive = $options !== [] && RoleAssignment::mayReplaceVolunteerType($actor, $user);

        return response()->json([
            'message' => $message,
            'data' => $this->present($user) + [
                'approved_at' => $user->approved_at,
                'providers' => $user->socialiteUsers()->pluck('provider')->unique()->values(),
                // as in the admin panel: the rest of their roles only for who may see the roles
                'other_roles' => $actor->can('view_any_role')
                    ? $user->roles->where('volunteer_type', false)->pluck('name')->sort()->values()
                    : [],
                'can' => [
                    'approve' => $mayDecide && $mayGive,
                    'reject' => $mayDecide,
                    'change_type' => $user->approved_at !== null && $mayGive && RoleAssignment::canAssign($actor, $user),
                ],
                // the volunteer types the signed-in user may give
                'type_options' => collect($options)->map(fn(string $name, int $id) => ['id' => $id, 'name' => $name])->values(),
            ],
        ]);
    }
}
