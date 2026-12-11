<?php

namespace App\Http\Requests\Laboratorium;

use App\Models\LabTest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Ganti seluruh rentang rujukan satu item (Observation.referenceRange). */
class SaveRujukanLabRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', LabTest::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'rujukan' => ['present', 'array', 'max:30'],
            'rujukan.*.kelompok' => ['required', 'string', 'max:100'],
            'rujukan.*.nilaiNormal' => ['required', 'string', 'max:255'],
            'rujukan.*.batasBawah' => ['nullable', 'numeric', 'between:-999999999,999999999'],
            'rujukan.*.batasAtas' => ['nullable', 'numeric', 'between:-999999999,999999999'],
            'rujukan.*.satuan' => ['nullable', 'string', 'max:30'],
            'rujukan.*.nilaiKritis' => ['nullable', 'string', 'max:100'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            foreach ((array) $this->input('rujukan', []) as $i => $r) {
                $lo = $r['batasBawah'] ?? null;
                $hi = $r['batasAtas'] ?? null;
                if (is_numeric($lo) && is_numeric($hi) && (float) $lo > (float) $hi) {
                    $v->errors()->add("rujukan.$i.batasAtas", 'Batas atas harus lebih besar atau sama dengan batas bawah.');
                }
            }
        }];
    }

    public function attributes(): array
    {
        return [
            'rujukan.*.kelompok' => 'kelompok', 'rujukan.*.nilaiNormal' => 'nilai rujukan',
            'rujukan.*.batasBawah' => 'batas bawah', 'rujukan.*.batasAtas' => 'batas atas',
        ];
    }
}
