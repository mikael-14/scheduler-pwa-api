<?php
namespace App\Filament\Resources\ScheduleTypes\Api\Handlers;

use Illuminate\Http\Request;
use Rupadana\ApiService\Http\Handlers;
use Spatie\QueryBuilder\QueryBuilder;
use App\Filament\Resources\ScheduleTypes\ScheduleTypeResource;
use App\Filament\Resources\ScheduleTypes\Api\Transformers\ScheduleTypeTransformer;

class PaginationHandler extends \App\Http\Handlers\ApprovedHandler
{
    public static string | null $uri = '/';
    public static string | null $resource = ScheduleTypeResource::class;
    protected static string $permission = 'view_any_schedule_type';

    /** Same as the schedules list (Schedules\Api\Handlers\PaginationHandler). */
    private const MAX_PER_PAGE = 500;


    /**
     * List of ScheduleType
     *
     * @param Request $request
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    public function handler()
    {
        // a whole number within limits (the app asks for 500): never a client value straight into the query
        $perPage = request()->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:' . self::MAX_PER_PAGE],
        ])['per_page'] ?? null;

        // each type's active schedules (whether it can be deleted) and last slot (whether it ended), in one query; by name unless sorted
        $query = static::getEloquentQuery()->withCount('schedules')->withMax('slots', 'end')->with('managers');
        if (! request()->query('sort')) {
            $query->orderBy('name');
        }

        $query = QueryBuilder::for($query)
        ->allowedFields($this->getAllowedFields() ?? [])
        ->allowedSorts($this->getAllowedSorts() ?? [])
        ->allowedFilters($this->getAllowedFilters() ?? [])
        ->allowedIncludes($this->getAllowedIncludes() ?? [])
        ->paginate($perPage === null ? null : (int) $perPage)
        ->appends(request()->query());

        return ScheduleTypeTransformer::collection($query);
    }
}
