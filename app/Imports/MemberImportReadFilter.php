<?php

namespace App\Imports;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

class MemberImportReadFilter implements IReadFilter
{
    /**
     * @var array<string, true>
     */
    private array $columns = [];

    /**
     * @param  array<string, int>  $columnIndexes
     */
    public function __construct(array $columnIndexes)
    {
        foreach ($columnIndexes as $columnIndex) {
            $this->columns[Coordinate::stringFromColumnIndex($columnIndex)] = true;
        }
    }

    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
    {
        return isset($this->columns[strtoupper($columnAddress)]);
    }
}
