<?php

namespace App\Models;

use App\Services\AuditTags;
use App\Services\RoleAssignment;
use App\Services\RoleManagement;
use Illuminate\Auth\Access\AuthorizationException;
use OwenIt\Auditing\Contracts\Auditable;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * The roles (config/permission.php models.role), audited: renaming a role is in its history, and
 * so are the permissions it is given or loses (App\Listeners\RecordRoleChanges).
 *
 * @property int $id
 * @property string $name
 * @property string $guard_name
 * @property bool $assignable off: only a super admin gives, removes, edits or deletes it
 */
class Role extends SpatieRole implements Auditable
{
	use \OwenIt\Auditing\Auditable;

	protected $attributes = ['assignable' => true];

	protected $casts = ['assignable' => 'boolean'];

	/**
	 * RoleManagement's rules wherever a role is saved by someone signed in (the form, restoring an
	 * audit, ...), not only on the screens. The system (seeders, commands) is not limited.
	 */
	protected static function booted(): void
	{
		static::saving(function (self $role) {
			$actor = auth()->user();
			if (! $actor instanceof User || RoleAssignment::isSuperAdmin($actor)) {
				return;
			}

			// as it is in the database, not as it is about to become
			$saved = $role->exists ? static::query()->find($role->getKey()) : null;

			$allowed = $saved
				? RoleManagement::mayManage($actor, $saved) && $role->assignable === $saved->assignable
				: $role->assignable;

			if (! $allowed || RoleManagement::isSuperAdminName($role->name)) {
				throw new AuthorizationException();
			}
		});
	}

	public function model_has_roles()
	{
		return $this->hasMany(ModelHasRole::class);
	}

	/** The audit's tags: the role's name, and "permissions" when those changed. See AuditTags. */
	public function generateTags(): array
	{
		return AuditTags::make($this, [
			'role',
			$this->name,
			$this->getAuditEvent() === 'permissions' ? 'permissions' : null,
		]);
	}
}
