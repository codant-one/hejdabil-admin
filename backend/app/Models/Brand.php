<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Brand extends Model
{
    use HasFactory, SoftDeletes;

    protected $guarded = [];

    protected static function booted(): void
    {
        // The foreign key restricts the deletion, so the trashed models have to be purged first
        static::forceDeleting(function (self $brand) {
            $brand->models()->onlyTrashed()->get()->each->forceDelete();
        });

        // The logo is only removed when the record leaves the trash for good
        static::forceDeleted(function (self $brand) {
            if ($brand->logo) {
                deleteFile($brand->logo);
            }
        });
    }

    /**** Relationship ****/
    public function models(){
        return $this->hasMany(CarModel::class, 'brand_id', 'id');
    }

    /**** Scopes ****/
    public function scopeWhereSearch($query, $search) {
        $query->where('name', 'LIKE', '%' . $search . '%')
              ->orWhere('url', 'LIKE', '%' . $search . '%');
    }

    public function scopeWhereOrder($query, $orderByField, $orderBy) {
        $query->orderByRaw('(IFNULL('. $orderByField .', id)) '. $orderBy);
    }

    public function scopeApplyFilters($query, array $filters) {
        $filters = collect($filters);

        if ($filters->get('search')) {
            $query->whereSearch($filters->get('search'));
        }

        if ($filters->get('orderByField') || $filters->get('orderBy')) {
            $field = $filters->get('orderByField') ? $filters->get('orderByField') : 'order_id';
            $orderBy = $filters->get('orderBy') ? $filters->get('orderBy') : 'asc';
            $query->whereOrder($field, $orderBy);
        }
    }

    public function scopePaginateData($query, $limit) {
        if ($limit == 'all') {
            return collect(['data' => $query->get()]);
        }

        return $query->paginate($limit);
    }

    /**** Public methods ****/
    public static function createBrand($request) {

        $brand = self::create([
            'name' => $request->name,
            'url' => $request->url
        ]);
        
        return $brand;
    }

    public static function updateBrand($request, $brand) {

        $brand->update([
            'name' => $request->name,
            'url' => $request->url
        ]);

        return $brand;
    }

    public static function deleteBrand($id) {
        self::deleteBrands(array($id));
    }

    public static function deleteBrands($ids) {
        foreach ($ids as $id) {
            $brand = self::find($id);

            // One by one so the model events clear the cache
            $brand->models()->get()->each->delete();
            $brand->delete();
        }
    }

    // Called when restoring from the trash: bring back the models deleted with the brand
    public static function restoreItem($id, $metadata) {
        CarModel::onlyTrashed()
            ->where('brand_id', $id)
            ->whereIn('id', $metadata->model_ids ?? [])
            ->get()
            ->each->restore();
    }
}
