<?php

namespace App\Imports;

use App\Services\MemberImportPreviewWriter;
use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\WithChunkReading;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

class MembersWorkbookImport implements Import, WithChunkReading, WithMultipleSheets, WithReadFilter
{
    private const MAX_ARRAY_CELLS_PER_CHUNK = 25000;

    private MembersSheetImport $sheetImport;

    private int $maxColumnIndex;

    /**
     * @param  array<string, int>  $columnIndexes
     */
    public function __construct(
        private string $worksheetName,
        private array $columnIndexes,
        private int $headerRow,
        string $mode,
        MemberImportPreviewWriter $previewWriter,
        private int $maxChunkSize = 2500,
    ) {
        $this->maxColumnIndex = max($columnIndexes);
        $this->sheetImport = new MembersSheetImport(
            $columnIndexes,
            $headerRow,
            $mode,
            $previewWriter,
        );
    }

    public function sheets(): array
    {
        return [
            $this->worksheetName => $this->sheetImport,
        ];
    }

    public function chunkSize(): int
    {
        return max(1, min(
            $this->maxChunkSize,
            intdiv(self::MAX_ARRAY_CELLS_PER_CHUNK, $this->maxColumnIndex),
        ));
    }

    public function readFilter(): IReadFilter
    {
        return new MemberImportReadFilter($this->columnIndexes);
    }

    public function sheetImport(): MembersSheetImport
    {
        return $this->sheetImport;
    }
}
