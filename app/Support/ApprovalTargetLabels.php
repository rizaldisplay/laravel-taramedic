<?php

namespace App\Support;

use App\Enums\Approval\TargetType;
use App\Enums\UserRole;
use App\Models\User;

/**
 * Label penyetuju untuk UI: "Peran: Administrator" atau nama pengguna.
 * Nama pengguna dimuat sekali per daftar target.
 */
final class ApprovalTargetLabels
{
    /** @var array<int, string> */
    private array $users = [];

    /** @param iterable<array{type: string, value: string}> $targets */
    public static function for(iterable $targets): self
    {
        $self = new self;
        $ids = [];
        foreach ($targets as $t) {
            if ($t['type'] === TargetType::Pengguna->value && ctype_digit((string) $t['value'])) {
                $ids[] = (int) $t['value'];
            }
        }
        if ($ids !== []) {
            $self->users = User::query()->whereIn('id', array_unique($ids))->pluck('name', 'id')->all();
        }

        return $self;
    }

    /** @param array{type: string, value: string} $t @return array{type: string, value: string, label: string} */
    public function describe(array $t): array
    {
        $label = $t['type'] === TargetType::Peran->value
            ? 'Peran: '.(UserRole::tryFrom((string) $t['value'])?->label() ?? $t['value'])
            : ($this->users[(int) $t['value']] ?? 'Pengguna tidak ditemukan');

        return ['type' => $t['type'], 'value' => (string) $t['value'], 'label' => $label];
    }
}
