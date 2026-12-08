<?php
namespace App\Filament\Resources\ScheduleTypes\Api\Handlers;

use App\Filament\Resources\ScheduleTypes\Api\Transformers\ScheduleTypeTransformer;
use App\Filament\Resources\ScheduleTypes\ScheduleTypeResource;
use App\Models\ScheduleType;
use App\Services\ScheduleTypeManagers;
use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;

class AddManagerHandler extends \App\Http\Handlers\ApprovedHandler
{
    public static string | null $uri = '/{id}/managers';
    public static string | null $resource = ScheduleTypeResource::class;
    protected static string $permission = 'update_schedule_type';

    public static function getMethod()
    {
        return Handlers::POST;
    }

    public static function getModel()
    {
        return static::$resource::getModel();
    }

    /**
     * Add a manager to a schedule type
     *
     * By its managers (with `update_schedule_type`) or `manage_all_schedule_type`. Only people
     * who may decide on schedules and create types can be added (422 otherwise).
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function handler(Request $request)
    {
        $data = $request->validate(['user_id' => ['required', 'integer']]);
        $type = ScheduleType::find($request->route('id'));

        if (! $type) {
            return static::sendNotFoundResponse();
        }

        if (! ScheduleTypeManagers::canEdit($request->user(), $type)) {
            return response()->json(['message' => __('Only managers of this schedule type can change its managers.')], 403);
        }

        ScheduleTypeManagers::add($request->user(), $type, (int) $data['user_id']);

        return static::sendSuccessResponse(new ScheduleTypeTransformer($type->fresh('slots')), 'Manager added');
    }
}
