<?php

namespace App\Imports;

use App\Services\MemberImportPreviewWriter;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\OnEachRow;
use Maatwebsite\Excel\Concerns\WithColumnLimit;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStartRow;
use Maatwebsite\Excel\Events\AfterChunk;
use Maatwebsite\Excel\Row;
use PhpOffice\PhpSpreadsheet\Calculation\Exception as FormulaCalculationException;
use PhpOffice\PhpSpreadsheet\Calculation\Information\ErrorValue;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\RichText\RichText;

class MembersSheetImport implements OnEachRow, WithColumnLimit, WithEvents, WithStartRow
{
    private const HEADERS = ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'];

    private array $pendingRows = [];

    private bool $headersValidated = false;

    private int $processedChunks = 0;

    /**
     * @param  array<string, int>  $columnIndexes
     */
    public function __construct(
        private array $columnIndexes,
        private int $headerRow,
        private string $mode,
        private MemberImportPreviewWriter $previewWriter,
    ) {}

    public function startRow(): int
    {
        return $this->headerRow + 1;
    }

    public function headingRow(): int
    {
        return $this->headerRow;
    }

    public function endColumn(): string
    {
        return Coordinate::stringFromColumnIndex(max($this->columnIndexes));
    }

    public function registerEvents(): array
    {
        return [
            AfterChunk::class => function (AfterChunk $event): void {
                $this->flushChunk();
                $this->processedChunks++;
            },
        ];
    }

    public function onRow(Row $row): void
    {
        $excelRow = $row->getIndex();
        $worksheetRow = $row->getDelegate();
        $worksheet = $worksheetRow->getWorksheet();

        if (! $this->headersValidated) {
            foreach (self::HEADERS as $header) {
                $coordinate = Coordinate::stringFromColumnIndex($this->columnIndexes[$header]).$this->headerRow;
                $actualHeader = $worksheet->getCell($coordinate)->getValue();
                if (! is_string($actualHeader) || trim($actualHeader) !== $header) {
                    throw ValidationException::withMessages([
                        'file' => 'The selected worksheet headers changed while the workbook was being read. Please inspect it again.',
                    ]);
                }
            }

            $this->headersValidated = true;
        }

        $values = [];
        foreach (self::HEADERS as $header) {
            $coordinate = Coordinate::stringFromColumnIndex($this->columnIndexes[$header]).$excelRow;
            $cell = $worksheet->getCell($coordinate);
            $value = $cell->getValue();

            if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                if ($header !== 'No.') {
                    throw ValidationException::withMessages([
                        'file' => "The formula in {$header} at row {$excelRow} is not supported.",
                    ]);
                }

                $memberIdColumn = Coordinate::stringFromColumnIndex($this->columnIndexes['MemberID']);
                $expectedFormula = '=IF('.$memberIdColumn.$excelRow.'="","",ROW()-1)';
                if (! is_string($value) || strcasecmp(trim($value), $expectedFormula) !== 0) {
                    throw ValidationException::withMessages([
                        'file' => "The formula in No. at row {$excelRow} is not supported.",
                    ]);
                }

                try {
                    $value = $cell->getCalculatedValue();
                } catch (FormulaCalculationException) {
                    throw ValidationException::withMessages([
                        'file' => "The formula in No. at row {$excelRow} could not be calculated.",
                    ]);
                }

                if (ErrorValue::isError($value, true)) {
                    throw ValidationException::withMessages([
                        'file' => "The formula in No. at row {$excelRow} could not be calculated.",
                    ]);
                }
            } elseif ($value instanceof RichText) {
                $value = $value->getPlainText();
            }

            $values[$header] = $value === null ? '' : trim((string) $value);
        }

        if ($this->isEmptyRow($values)) {
            return;
        }

        $recordNumber = $values['No.'];
        $memberId = $values['MemberID'];
        $name = $values['Name'];
        $status = $values['Status'];
        $room = $values['Room No.'];
        $remarks = $values['Remarks'];
        $issues = [];
        $normalizedStatus = match (strtolower(trim($status))) {
            'migs' => 'MIGS',
            'non-migs' => 'Non-MIGS',
            default => null,
        };

        if ($recordNumber === '' || filter_var($recordNumber, FILTER_VALIDATE_INT) === false || (int) $recordNumber < 1) {
            $issues[] = "Row {$excelRow}: No. must be a positive integer.";
        }

        if ($memberId === '') {
            $issues[] = "Row {$excelRow}: MemberID is required.";
        }

        if ($name === '') {
            $issues[] = "Row {$excelRow}: Name is required.";
        }

        if ($normalizedStatus === null) {
            $issues[] = "Row {$excelRow}: Status must be MIGS or Non-MIGS.";
        } else {
            $status = $normalizedStatus;
        }

        $normalizedRoom = ($room === '' || preg_match('/^-+$/', $room) === 1) ? null : $room;

        $this->pendingRows[] = [
            'excel_row' => $excelRow,
            'record_number' => $recordNumber,
            'member_id' => $memberId,
            'name' => $name,
            'status' => $status,
            'room_number' => $normalizedRoom,
            'remarks' => $remarks === '' ? null : $remarks,
            'issues' => $issues,
            'record' => [
                'record_number' => (int) $recordNumber,
                'member_id' => $memberId,
                'name' => $name,
                'status' => $status,
                'room_number' => $normalizedRoom,
                'remarks' => $remarks === '' ? null : $remarks,
            ],
        ];
    }

    public function processedChunks(): int
    {
        return $this->processedChunks;
    }

    private function flushChunk(): void
    {
        if ($this->pendingRows === []) {
            return;
        }

        $this->previewWriter->appendRows($this->pendingRows);
        $this->pendingRows = [];
    }

    private function isEmptyRow(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }
}
