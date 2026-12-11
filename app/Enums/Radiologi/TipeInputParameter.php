<?php

namespace App\Enums\Radiologi;

/** Tipe isian parameter teknis akuisisi (kVp, mAs, DLP, dosis kontras, dll.). */
enum TipeInputParameter: string
{
    case Angka = 'Angka';
    case Teks = 'Teks';
    case Pilihan = 'Pilihan';
}
