<?php
namespace App\Filament\Resources\ScheduleTypes\Api\Handlers;

use App\Filament\Resources\ScheduleTypes\Api\Transformers\ScheduleTypeTransformer;
use App\Filament\Resources\ScheduleTypes\ScheduleTypeResource;
use App\Models\ScheduleType;
use App\Models\User;
use App\Services\ScheduleTypeManagers;
use App\Services\ScheduleTypeScope;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

/**
 * Who can be added as a manager of a type: active people who may decide on schedules and create
 * types (ScheduleTypeManagers::candidates), the ones already on the list marked.
 */
class ManagersHandler extends \App\Http\Handlers\ApprovedHandler
{
    public static string | null $uri = '/{id}/manager-candidates';
    public static string | null $resource = ScheduleTypeResource::class;
    protected static string $permission = 'update_schedule_type';

    public static function getMethod()
    {
        return Handlers::GET;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * People who can manage a schedule type
     *
     * For the type's managers (with `update_schedule_type`) or `manage_all_schedule_type`.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $type = ScheduleType::find($request->route('id'));

        if (! $type) {
            return static::sendNotFoundResponse();
        }

        if (! ScheduleTypeManagers::canEdit($request->user(), $type)) {
            return response()->json(['message' => __('Only managers of this schedule type can change its managers.')], 403);
        }

        $managers = ScheduleTypeScope::managerIds($type->id);

        return response()->json([
            'data' => ScheduleTypeManagers::candidates()
                ->orderBy('name')
                ->get(['id', 'name', 'avatar_url'])
                ->unique('id')
                ->map(fn(User $user) => ScheduleTypeTransformer::person($user) + [
                    'manager' => in_array($user->id, $managers, true),
                ])
                ->values(),
        ]);
    }
}
