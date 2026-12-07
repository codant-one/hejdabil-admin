<?php

namespace App\Http\Controllers;

use App\Services\TrashDependencyService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Routing\Controller as BaseController;

class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;

    /**
     * Response refusing to trash a record that others still need, or null if it can be deleted.
     */
    protected function inUseResponse(Model $item, string $message): ?JsonResponse
    {
        $dependencies = new TrashDependencyService();
        $tables = $dependencies->softDeleteBlockingTables($item);

        if (empty($tables)) {
            return null;
        }

        $usedBy = $dependencies->describe($tables);

        return response()->json([
            'success' => false,
            'feedback' => 'has_dependencies',
            'message' => $message.' Används av: '.$usedBy.'.',
            'data' => [
                'dependencies' => $tables,
                'used_by' => $usedBy
            ]
        ], 409);
    }

    protected function resolveSmsSenderForCurrentUser(): ?string
    {
        $user = Auth::user();

        if (!$user) {
            return null;
        }

        if ($user->hasAnyRole(['SuperAdmin', 'Administrator'])) {
            return null;
        }

        $user->loadMissing('supplier.boss');

        if ($user->hasRole('Supplier')) {
            return $user->supplier?->sms_sender ?: null;
        }

        if ($user->hasRole('User')) {
            return $user->supplier?->boss?->sms_sender ?: null;
        }

        return null;
    }
}
