<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

use Carbon\Carbon;

class SupplierActivity extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'completed_at' => 'datetime',
    ];
    
    /**** Relationship ****/
    public function user(){
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function supplier() {
        return $this->belongsTo(Supplier::class, 'supplier_id', 'id');
    }


    /**** Scopes ****/
    public function scopeWhereSearch($query, $search) {
        $query->where(function ($q) use ($search) {
            $q->where('description', 'LIKE', '%' . $search . '%')
              ->orWhere('entity_type', 'LIKE', '%' . $search . '%')
              ->orWhere('action_type', 'LIKE', '%' . $search . '%')
              ->orWhere('title', 'LIKE', '%' . $search . '%')
              ->orWhere('metadata', 'LIKE', '%' . $search . '%')
              ->orWhereHas('user', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('name', 'LIKE', '%' . $search . '%')
                         ->orWhere('last_name', 'LIKE', '%' . $search . '%')
                         ->orWhere('email', 'LIKE', '%' . $search . '%')
                         ->orWhereRaw("CONCAT(name, ' ', last_name) LIKE ?", ['%' . $search . '%']);
                });
            });
        });
    }

    public function scopeWhereSearchActionDeleted($query, $search) {
        $query->where(function ($q) use ($search) {
            $q->where('entity_type', 'LIKE', '%' . $search . '%')
              ->orWhere('title', 'LIKE', '%' . $search . '%')
              ->orWhere('metadata', 'LIKE', '%' . $search . '%')
              ->orWhereHas('user', function ($uq) use ($search) {
                $uq->where(function ($inner) use ($search) {
                    $inner->where('name', 'LIKE', '%' . $search . '%')
                         ->orWhere('last_name', 'LIKE', '%' . $search . '%')
                         ->orWhere('email', 'LIKE', '%' . $search . '%')
                         ->orWhereRaw("CONCAT(name, ' ', last_name) LIKE ?", ['%' . $search . '%']);
                });
            });
        });
    }

    public function scopeWhereOrder($query, $orderByField, $orderBy) {
        $query->orderByRaw('(IFNULL('. $orderByField .', id)) '. $orderBy);
    }

    public function scopeApplyFilters($query, array $filters, bool $filterSupplier = true) {
        $filters = collect($filters);

        if ($filterSupplier) {
            if ($filters->get('supplier_id') !== null) {
                $query->where('supplier_id', $filters->get('supplier_id'));
            } else if(Auth::check() && Auth::user()->getRoleNames()[0] === 'Supplier') {
                $query->where('supplier_id', Auth::user()->supplier->id);
            } else if(Auth::check() && Auth::user()->getRoleNames()[0] === 'User') {
                $query->where('supplier_id', Auth::user()->supplier->boss_id);
            }
        }

        if ($filters->get('user_id') !== null) {
            $query->where('user_id', $filters->get('user_id'));
        }

        if ($filters->get('module') !== null) {
            $query->where('entity_type', $filters->get('module'));
            // $query->where('entity_type', 'LIKE', '%' . $filters->get('module') . '%');
        }

        if ($filters->get('search')) {
            if ($filters->get('action') !== 'delete') {
                $query->whereSearch($filters->get('search'));
            } else {
                $query->whereSearchActionDeleted($filters->get('search'));
            }
        }

        if ($filters->get('date_from') && $filters->get('date_to')) {
            $filter = [
                [Carbon::parse($filters->get('date_from'))->format('Y-m-d').' 00:00:00'],
                [Carbon::parse($filters->get('date_to'))->format('Y-m-d').' 23:59:59']
            ];
            $query->whereBetween('created_at', $filter);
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
    public static function createActivity($request) {

        $isSupplier = Auth::check() && Auth::user()->getRoleNames()[0] === 'Supplier';
        $isUser = Auth::user()->getRoleNames()[0] === 'User';
        $supplier_id = match (true) {
            $isSupplier => Auth::user()->supplier->id,
            $isUser => Auth::user()->supplier->boss_id,
            ($request['supplier_id'] ?? null) === 'null' => null,
            default => $request['supplier_id'] ?? null,
        };

        $activity = self::create([
            'user_id' => Auth::user()->id,
            'supplier_id' => $supplier_id,
            'entity_id' => $request['entity_id'],
            'entity_type' => $request['entity_type'],
            'action_type' => $request['action_type'],
            'title' => $request['title'],
            'description' => $request['description'],
            'icon' => $request['icon'],
            'route' => $request['route'] ?? null,
            'metadata' => $request['metadata'] ?? null,
        ]);
        
        return $activity;
    }

    /**
     * For records restored without using their own trash entry: closes their pending
     * delete activities and returns the metadata of the latest one.
     */
    public static function markDeletionAsRestored(array $entityTypes, $entityId): ?object {
        $deletions = self::whereIn('entity_type', $entityTypes)
            ->where('entity_id', $entityId)
            ->where('action_type', 'LIKE', 'delete%')
            ->where('state_id', 2)
            ->latest('id')
            ->get();

        foreach ($deletions as $deletion) {
            $deletion->update(['state_id' => 1]);
        }

        return json_decode($deletions->first()?->metadata ?? 'null');
    }

    public static function deleteActivity($id) {
        self::deleteActivities(array($id));
    }

    public static function deleteActivities($ids) {
        foreach ($ids as $id) {
            $activity = self::find($id);
            $activity->delete();
        }
    }
}
