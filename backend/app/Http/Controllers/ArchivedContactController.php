<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;

use Spatie\Permission\Middlewares\PermissionMiddleware;

use App\Models\ArchivedContact;
use App\Models\ArchivedContactFile;

class ArchivedContactController extends Controller
{
    public function __construct()
    {
        $this->middleware(PermissionMiddleware::class . ':view contact|administrator')->only(['index']);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {

            $limit = $request->has('limit') ? $request->limit : 10;
        
            $query = ArchivedContact::applyFilters(
                                $request->only([
                                    'search',
                                    'orderByField',
                                    'orderBy'
                                ])
                            );

            if ($limit == -1) {
                $allArchived = $query->get();
                $archived = new \Illuminate\Pagination\LengthAwarePaginator(
                    $allArchived,
                    $allArchived->count(),
                    max($allArchived->count(), 1),
                    1
                );
            } else {
                $archived = $query->paginate($limit);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'contacts' => $archived,
                    'contactsTotalCount' => $archived->total()
                ]
            ]);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
              'success' => false,
              'message' => 'database_error',
              'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        try {

            $archived = ArchivedContact::find($id);

            if (!$archived)
                return response()->json([
                    'sucess' => false,
                    'feedback' => 'not_found',
                    'message' => 'Registret hittades inte'
                ], 404);

            return response()->json([
                'success' => true,
                'data' => [ 
                    'contacts' => $archived
                ]
            ]);

        } catch(\Illuminate\Database\QueryException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'database_error',
                'exception' => $ex->getMessage()
            ], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id): JsonResponse
    {
    
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
    
    }
}
