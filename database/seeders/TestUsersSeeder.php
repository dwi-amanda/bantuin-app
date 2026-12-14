<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Akun tetap untuk testing manual via Postman -- semua sudah
 * campus_verified=true & email_verified_at terisi dari awal, jadi tidak
 * perlu klik link verifikasi atau tinker manual tiap kali testing ulang.
 *
 * Pakai updateOrCreate() (bukan create()) supaya seeder ini AMAN dijalankan
 * berkali-kali -- tidak akan error "email sudah dipakai" kalau kamu jalankan
 * ulang setelah migrate:fresh --seed.
 */
class TestUsersSeeder extends Seeder
{
    public function run(): void
    {

        // Sekalian bikin admin -- supaya tidak perlu tinker manual lagi
        // untuk promosikan akun jadi admin (lihat masalah sebelumnya).
        User::updateOrCreate(
            ['email' => 'admin@unesa.ac.id'],
            [
                'name' => 'Admin',
                'password' => Hash::make('Password123'),
                'phone' => '081234500003',
                'campus_verified' => true,
                'email_verified_at' => now(),
                'is_admin' => true,
            ]
        );
    }
}