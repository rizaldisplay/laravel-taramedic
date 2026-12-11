<?php

namespace App\Enums\Approval;

/** Penyetuju sebuah tahap: semua pengguna dengan peran tertentu, atau satu pengguna. */
enum TargetType: string
{
    case Peran = 'peran';
    case Pengguna = 'pengguna';
}
