<?php

declare(strict_types=1);

namespace App\Exports;

use App\Enums\SaasLeadChannelEnum;
use App\Enums\SaasLeadStatusEnum;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class SaasLeadsExport implements FromCollection, WithHeadings, WithMapping, ShouldAutoSize, WithStyles
{
    public function __construct(
        protected Collection $leads
    ) {
    }

    public function collection(): Collection
    {
        return $this->leads;
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'Farmacia',
            'Dueño',
            'Teléfono',
            'Canal',
            'Estado',
            'Próximo seguimiento',
        ];
    }

    /**
     * @param \App\Models\SaasLead $lead
     * @return array<int, string|null>
     */
    public function map($lead): array
    {
        $channel = $lead->channel instanceof SaasLeadChannelEnum
            ? $lead->channel->label()
            : (SaasLeadChannelEnum::tryFrom((string) $lead->channel)?->label() ?? (string) $lead->channel);

        $status = $lead->status instanceof SaasLeadStatusEnum
            ? $lead->status->label()
            : (SaasLeadStatusEnum::tryFrom((string) $lead->status)?->label() ?? (string) $lead->status);

        return [
            $lead->pharmacy_name ?? '',
            $lead->owner_name ?? '',
            $lead->phone ?? '',
            $channel,
            $status,
            $lead->next_follow_up_at?->format('Y-m-d') ?? '',
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
