<?php

namespace App\Http\Controllers;

use RuntimeException;
use ZipArchive;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

use Spatie\Permission\Middlewares\PermissionMiddleware;

use App\Models\ArchivedContact;
use App\Models\ArchivedContactFile;
use App\Models\SupplierActivity;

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
        
            $query = ArchivedContact::with(['files.state', 'files.payoutState'])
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
                $this->addFileSizes($contact->files);
                $groups = $contact->files->groupBy('type');
                $zipSizes = $groups->map(function ($files) {
                    $zipPath = $this->createZip($files);
                    if ($zipPath === null) {
                        return null;
                    }

                    try {
                        $size = filesize($zipPath);
                        if ($size === false) {
                            throw new RuntimeException('Could not read archive size.');
                        }

                        return $size;
                    } finally {
                        $this->deleteTemporaryZip($zipPath);
                    }
                });
                $contact->setAttribute('files_by_type', (object) $groups->toArray());
                $contact->setAttribute('zip_sizes_by_type', (object) $zipSizes->toArray());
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
        } catch (RuntimeException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'server_error',
                'exception' => $ex->getMessage(),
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
        
            $query = ArchivedContactFile::with(['state', 'payoutState'])
                        ->where('archived_contact_id', $request->id)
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

            $this->addFileSizes($archived->getCollection());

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
        } catch (RuntimeException $ex) {
            return response()->json([
                'success' => false,
                'message' => 'server_error',
                'exception' => $ex->getMessage(),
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
        $zipPath = null;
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

            $contact = ArchivedContact::findOrFail($request->id);
            $this->addFileSizes($files);
            $zipPath = $this->createZip($files);
            if ($zipPath === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Inga PDF-filer hittades för den valda kontakten.',
                ], 404);
            }

            $response = response()->download($zipPath, 'files.zip', [
                'Content-Type' => 'application/zip',
            ])->deleteFileAfterSend(true);

            SupplierActivity::createActivity([
                'entity_id' => $contact->id,
                'entity_type' => 'contacts',
                'action_type' => 'download_contact',
                'title' => 'Kontoarkiv för '.$contact->company.' nedladdat',
                'description' => 'Dokument från kontoarkivet har laddats ner som ZIP.',
                'icon' => 'custom-dokument-ilager',
                'route' => '/dashboard/admin/contacts',
                'metadata' => json_encode([
                    'archived_contact_id' => $contact->id,
                    'company' => $contact->company,
                    'full_name' => $contact->full_name,
                    'file_type' => $request->input('type'),
                    'file_ids' => $files->whereNotNull('size_bytes')->pluck('id')->all(),
                ], JSON_THROW_ON_ERROR),
            ]);

            return $response;
        } catch (\Throwable $ex) {
            if ($zipPath !== null && is_file($zipPath)) {
                $this->deleteTemporaryZip($zipPath);
            }
            Log::error('Archived contact ZIP download failed.', [
                'archived_contact_id' => $request->id,
                'exception' => $ex,
            ]);
            return response()->json([
                'success' => false,
                'message' => 'server_error '.$ex->getMessage(),
                'exception' => $ex->getMessage()
            ], 500);
        }

    }

    private function addFileSizes(Collection $files): void
    {
        foreach ($files as $file) {
            $relativePath = ltrim((string) $file->file, '/');
            $path = storage_path('app/public/'.$relativePath);
            if ($relativePath === '' || !is_file($path)) {
                Log::warning('Archived contact file is unavailable.', ['file_id' => $file->id]);
                $file->setAttribute('size_bytes', null);
                continue;
            }

            $size = filesize($path);
            if ($size === false) {
                throw new RuntimeException("Could not read archived file size: {$file->id}");
            }
            $file->setAttribute('size_bytes', $size);
        }
    }

    private function createZip(Collection $files): ?string
    {
        $files = $files->filter(fn ($file) => $file->size_bytes !== null);
        if ($files->isEmpty()) {
            return null;
        }

        File::ensureDirectoryExists(storage_path('app/tmp'));
        $zipPath = storage_path('app/tmp/agreements_'.Str::uuid().'.zip');
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Kunde inte skapa zip-filen.');
        }

        $completed = false;
        try {
            $usedEntryNames = [];
            foreach ($files as $file) {
                $relativePath = ltrim((string) $file->file, '/');
                $entryName = basename($relativePath);
                if (isset($usedEntryNames[$entryName])) {
                    $entryName = $file->id.'_'.$entryName;
                }
                $usedEntryNames[$entryName] = true;
                if (!$zip->addFile(storage_path('app/public/'.$relativePath), $entryName)) {
                    throw new RuntimeException("Could not add archived file to ZIP: {$file->id}");
                }
            }
            $completed = true;
        } finally {
            $closed = $zip->close();
            if ((!$completed || !$closed) && is_file($zipPath)) {
                $this->deleteTemporaryZip($zipPath);
            }
        }

        if (!$closed) {
            throw new RuntimeException('Could not finalize archive.');
        }

        return $zipPath;
    }

    private function deleteTemporaryZip(string $path): void
    {
        if (!File::delete($path)) {
            throw new RuntimeException('Could not remove temporary archive.');
        }
    }
}
