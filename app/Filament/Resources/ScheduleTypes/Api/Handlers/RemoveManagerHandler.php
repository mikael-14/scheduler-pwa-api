<?php
namespace App\Filament\Resources\ScheduleTypes\Api\Handlers;

use App\Filament\Resources\ScheduleTypes\Api\Transformers\ScheduleTypeTransformer;
use App\Filament\Resources\ScheduleTypes\ScheduleTypeResource;
use App\Models\ScheduleType;
use App\Services\ScheduleTypeManagers;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class RemoveManagerHandler extends \App\Http\Handlers\ApprovedHandler
{
    public static string | null $uri = '/{id}/managers/{userId}';
    public static string | null $resource = ScheduleTypeResource::class;
    protected static string $permission = 'update_schedule_type';

    public static function getMethod()
    {
        return Handlers::DELETE;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Remove a manager from a schedule type
     *
     * By its managers (with `update_schedule_type`) or `manage_all_schedule_type`. The creator of
     * the type is only removed by `manage_all_schedule_type` (422 otherwise).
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

        ScheduleTypeManagers::remove($request->user(), $type, (int) $request->route('userId'));

        return static::sendSuccessResponse(new ScheduleTypeTransformer($type->fresh('slots')), 'Manager removed');
    }
}
