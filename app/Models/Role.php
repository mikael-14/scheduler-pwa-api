<?php

namespace App\Models;

use App\Services\AuditTags;
use App\Services\RoleAssignment;
use App\Services\RoleManagement;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Event;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Events\AuditCustom;
use Spatie\Permission\Models\Role as SpatieRole;

/**
 * The roles (config/permission.php models.role), audited: renaming a role is in its history, and
 * so are the permissions it is given or loses (App\Listeners\RecordRoleChanges) and who can give
 * it (setAssigners).
 *
 * @property int $id
 * @property string $name
 * @property string $guard_name
 * @property bool $volunteer_type a person has at most one of these roles, chosen in the PWA (RoleAssignment)
 */
class Role extends SpatieRole implements Auditable
{
	use \OwenIt\Auditing\Auditable;

	protected $casts = [
		'volunteer_type' => 'boolean',
	];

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

			if (($saved && ! RoleManagement::mayManage($actor, $saved)) || RoleManagement::isSuperAdminName($role->name)) {
				throw new AuthorizationException();
			}
		});
	}

	/** The volunteer types (Voluntário Experiente, Voluntário Novo, Externo): see RoleAssignment. */
	public function scopeVolunteerTypes(Builder $query): void
	{
		$query->where('volunteer_type', true)->where('guard_name', 'web');
	}

	/** Marks the role as a volunteer type, or not. Only for a super admin, as setAssigners. */
	public function markVolunteerType(bool $on): void
	{
		$actor = auth()->user();
		if ($actor instanceof User && ! RoleAssignment::isSuperAdmin($actor)) {
			throw new AuthorizationException();
		}

		if ((bool) $this->volunteer_type !== $on) {
			$this->volunteer_type = $on;
			$this->save();
		}
	}

	/** The roles whose members can give this one ("Can be assigned by"); none: open, anyone allowed to give roles. */
	public function assigners(): BelongsToMany
	{
		return $this->belongsToMany(self::class, 'role_assigners', 'role_id', 'assigner_role_id');
	}

	/** The roles that members of this one can give. */
	public function assignable(): BelongsToMany
	{
		return $this->belongsToMany(self::class, 'role_assigners', 'assigner_role_id', 'role_id');
	}

	/**
	 * Replaces who can give this role, with an entry in its history ("assigners: before → after").
	 * Only for a super admin: callers check (the role pages); refused for anyone else signed in.
	 *
	 * @param  array<int|string>  $roleIds
	 */
	public function setAssigners(array $roleIds): void
	{
		$actor = auth()->user();
		if ($actor instanceof User && ! RoleAssignment::isSuperAdmin($actor)) {
			throw new AuthorizationException();
		}

		$names = fn() => $this->assigners()->pluck('name')->sort()->implode(', ');
		$before = $names();

		// the super admin role may be listed: it gives everything anyway, so listing only it
		// protects a role for a super admin alone
		$ids = static::query()
			->whereKey(array_map('intval', $roleIds))
			->pluck('id')
			->all();
		$this->assigners()->sync($ids);

		$after = $names();
		if ($before === $after) {
			return;
		}

		$this->auditEvent = 'assigners';
		$this->isCustomEvent = true;
		$this->auditCustomOld = ['assigners' => $before];
		$this->auditCustomNew = ['assigners' => $after];

		try {
			Event::dispatch(new AuditCustom($this));
		} finally {
			$this->auditCustomOld = $this->auditCustomNew = null;
			$this->isCustomEvent = false;
			$this->auditEvent = null;
		}
	}

	public function model_has_roles()
	{
		return $this->hasMany(ModelHasRole::class);
	}

	/** The audit's tags: the role's name, and "permissions" / "assigners" when those changed. See AuditTags. */
	public function generateTags(): array
	{
		return AuditTags::make($this, [
			'role',
			$this->name,
			in_array($this->getAuditEvent(), ['permissions', 'assigners'], true) ? $this->getAuditEvent() : null,
		]);
	}
}
