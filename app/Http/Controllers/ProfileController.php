<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Requests\UploadAvatarRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ProfileController extends Controller
{
    // FR 1.6: lihat profil sendiri
    public function show(Request $request)
    {
        return $this->success($request->user(), 'Profil berhasil diambil.');
    }

    // FR 1.6 & 1.7: ubah profil + data mahasiswa (NIM/prodi/fakultas)
    public function update(UpdateProfileRequest $request)
    {
        $user = $request->user();
        $user->update($request->validated());

        return $this->success($user->fresh(), 'Profil berhasil diperbarui.');
    }

    // FR 1.8: upload/ganti foto profil
    public function uploadAvatar(UploadAvatarRequest $request)
    {
        $user = $request->user();

        /** @var \Illuminate\Filesystem\FilesystemAdapter $publicDisk */
        $publicDisk = Storage::disk('public');

        // Hapus foto lama jika tersedia
        if ($user->avatar_path) {
            $publicDisk->delete($user->avatar_path);
        }

        // Simpan foto baru
        $path = $request->file('avatar')->store('avatars', 'public');

        $user->update([
            'avatar_path' => $path,
        ]);

        return $this->success([
            'avatar_path' => $path,
            'avatar_url' => $publicDisk->url($path),
        ], 'Foto profil berhasil diperbarui.');
    }
}
