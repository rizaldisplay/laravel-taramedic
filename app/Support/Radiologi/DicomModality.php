<?php

namespace App\Support\Radiologi;

/**
 * Kode modalitas akuisisi DICOM (PS3.16 CID 29) yang lazim di klinik/RS.
 * Dipakai di ImagingStudy.modality / series.modality SATUSEHAT.
 */
final class DicomModality
{
    public const SYSTEM = 'http://dicom.nema.org/resources/ontology/DCM';

    public const CODES = [
        'CR' => 'Computed Radiography',
        'DX' => 'Digital Radiography',
        'CT' => 'Computed Tomography',
        'MR' => 'Magnetic Resonance',
        'US' => 'Ultrasound',
        'MG' => 'Mammography',
        'RF' => 'Radio Fluoroscopy',
        'XA' => 'X-Ray Angiography',
        'IO' => 'Intra-oral Radiography',
        'PX' => 'Panoramic X-Ray',
        'NM' => 'Nuclear Medicine',
        'PT' => 'Positron emission tomography (PET)',
        'BMD' => 'Bone Mineral Densitometry',
        'OT' => 'Other',
    ];

    public static function display(?string $code): ?string
    {
        return $code === null ? null : (self::CODES[$code] ?? null);
    }
}
