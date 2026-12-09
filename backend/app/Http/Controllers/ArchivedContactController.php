<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use ZipArchive;

use Spatie\Permission\Middlewares\PermissionMiddleware;

use App\Models\ArchivedContact;
use App\Models\ArchivedContactFile;

class ArchivedContactController extends Controller
{
    public function __construct()
    {
        $this->middleware(PermissionMiddleware::class . ':view contacts|administrator')->only(['index']);
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request): JsonResponse
    {
        try {

            $limit = $request->has('limit') ? $request->limit : 10;
        
            $query = ArchivedContact::with('files')
                        ->withCount('files')
                        ->applyFilters(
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

            $archived->getCollection()->each(function ($contact) {
                $contact->setAttribute('files_by_type', (object) $contact->files->groupBy('type')->toArray());
            });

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
     * Display a listing of the resource.
     */
    public function files(Request $request): JsonResponse
    {
        try {

            $limit = $request->has('limit') ? $request->limit : 10;
        
            $query = ArchivedContactFile::where('archived_contact_id', $request->id)
                        ->where( function ($query) use ($request) {
                            if ($request->has('file_type')) {
                                $query->where('type', $request->file_type);
                            }
                        })
                        ->applyFilters(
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
                    'files' => $archived,
                    'filesTotalCount' => $archived->total()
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

    public function downloadZip(Request $request)
    {
        try {
            $files = ArchivedContactFile::where('archived_contact_id', $request->id)
                        ->where( function ($query) use ($request) {
                            if ($request->has('type') && $request->type !== null) {
                                $query->where('type', $request->type);
                            }
                        })->get();

            if ($files->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Inga filer hittades för nedladdning.',
                ], 404);
            }

            $tmpDir = storage_path('app/tmp');
            if (!is_dir($tmpDir))
                mkdir($tmpDir, 0775, true);

            $zipPath = $tmpDir.DIRECTORY_SEPARATOR.'agreements_'.Str::uuid().'.zip';
            $zip = new ZipArchive();

            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                return response()->json([
                    'success' => false,
                    'message' => 'Kunde inte skapa zip-filen.',
                ], 500);
            }

            $addedFiles = 0;
            $usedEntryNames = [];

            foreach ($files as $file) {
                $relativeFilePath = ltrim((string) ($file->file ?? ''), '/');

                if ($relativeFilePath === '')
                    continue;

                $absoluteFilePath = storage_path('app/public/'.$relativeFilePath);

                if (!is_file($absoluteFilePath))
                    continue;

                $entryName = basename($relativeFilePath);

                if (isset($usedEntryNames[$entryName]))
                    $entryName = $file->id.'_'.$entryName;

                $usedEntryNames[$entryName] = true;
                $zip->addFile($absoluteFilePath, $entryName);
                $addedFiles++;
            }

            $zip->close();

            if ($addedFiles === 0) {
                if (is_file($zipPath))
                    @unlink($zipPath);

                return response()->json([
                    'success' => false,
                    'message' => 'Inga PDF-filer hittades för den valda kontakten.',
                ], 404);
            }

            return response()->download($zipPath, 'files.zip', [
                'Content-Type' => 'application/zip',
            ])->deleteFileAfterSend(true);
        } catch (\Throwable $ex) {
            return response()->json([
                'success' => false,
                'message' => 'server_error '.$ex->getMessage(),
                'exception' => $ex->getMessage()
            ], 500);
        }
    }
}
