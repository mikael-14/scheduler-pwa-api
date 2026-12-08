<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Tests written before schedule type managers: their approval / *_any_schedule / ... permissions
     * held on every type, which is now `manage_all_schedule_type` (ScheduleTypeScope). Added when
     * any of the permissions is one that only holds on managed types.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    protected static function onEveryType(array $permissions): array
    {
        if (array_intersect($permissions, \App\Services\ScheduleTypeScope::SCOPED) === []) {
            return $permissions;
        }

        return array_values(array_unique([...$permissions, \App\Services\ScheduleTypeScope::MANAGE_ALL]));
    }

    /**
     * Test data made by "the system", like seeders and scheduled tasks: nobody signed in, so the
     * rules for people (e.g. only booking for yourself, ScheduleAccess::enforceOwner) don't apply.
     * Whoever was signed in is back afterwards.
     */
    protected function asSystem(callable $make): mixed
    {
        // every guard: sanctum also falls back to the web guard's user
        $signedIn = [];
        foreach (array_keys(config('auth.guards')) as $name) {
            $guard = $this->app['auth']->guard($name);
            if ($guard->hasUser()) {
                $signedIn[$name] = $guard->user();
            }
            $guard->forgetUser();
        }

        try {
            return $make();
        } finally {
            foreach ($signedIn as $name => $user) {
                $this->app['auth']->guard($name)->setUser($user);
            }
        }
    }
}
