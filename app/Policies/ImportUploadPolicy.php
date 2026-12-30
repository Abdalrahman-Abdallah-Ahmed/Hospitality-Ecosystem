<?php

namespace App\Policies;

use App\Enums\ImportKind;
use App\Models\ImportUpload;
use App\Models\User;
use App\Policies\Concerns\ChecksPermissions;
use Illuminate\Auth\Access\Response;

/**
 * Who may import a kind of record may upload, match, check, import and discard
 * its files (spec 055), whoever in the hotel uploaded them.
 */
class ImportUploadPolicy
{
    use ChecksPermissions;

    public function viewAny(User $user, ImportKind $kind): bool
    {
        return $this->mayImport($user, $kind);
    }

    public function create(User $user, ImportKind $kind): bool
    {
        return $this->mayImport($user, $kind);
    }

    /**
     * Every action on one upload. Another hotel's is not found rather than
     * forbidden, so not even its existence is confirmed.
     */
    public function use(User $user, ImportUpload $upload): Response|bool
    {
        if ($upload->hotel_id !== $user->hotel?->id) {
            return Response::denyAsNotFound();
        }

        return $this->mayImport($user, $upload->kind, $upload);
    }

    private function mayImport(User $user, ImportKind $kind, ?ImportUpload $upload = null): bool
    {
        foreach ($kind->permissions() as $permission) {
            if (! $this->allows($user, $permission, $upload)) {
                return false;
            }
        }

        return true;
    }
}
