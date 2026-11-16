<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;

use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

class ArchiveRequiredCampaing extends DefaultValueBinder implements WithCustomValueBinder, WithColumnFormatting, FromCollection, WithHeadings, WithMapping, WithChunkReading
{
    private $carteras;

    public function __construct($carteras)
    {
        $this->carteras = $carteras;
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if (is_int($value) || is_float($value))
        {
            $cell->setValueExplicit($value, DataType::TYPE_NUMERIC);
            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function chunkSize(): int
    {
        return 10;
    }

    public function startRow(): int
    {
        return 2;
    }

    public function columnFormats(): array
    {
        return [
            'B' => NumberFormat::FORMAT_NUMBER,
        ];
    }
    public function collection()
    {
        $this->carteras->each(function ($carteras)
        {
            $this->map($carteras);
        });
        return $this->carteras;
    }

    public function headings(): array
    {
        $columns = ["CARTERA", "REQUERIDOS"];
        return $columns;
    }


    public function map($carteras): array
    {
        $columns = [
            $carteras->nombre_cartera,
            '0'
        ];
        return $columns;
    }
}
