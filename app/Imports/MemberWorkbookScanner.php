<?php

namespace App\Imports;

use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use XMLReader;
use ZipArchive;

class MemberWorkbookScanner
{
    private const HEADERS = ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'];

    /**
     * @return array{candidates: array<int, array<string, mixed>>, worksheets: array<int, array<string, mixed>>}
     */
    public function scan(string $path): array
    {
        $archive = new ZipArchive;
        if ($archive->open($path) !== true) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded workbook could not be opened.',
            ]);
        }

        try {
            $worksheets = $this->worksheetEntries($path);
            if ($worksheets === []) {
                throw ValidationException::withMessages([
                    'file' => 'The workbook does not contain any worksheets.',
                ]);
            }

            $sharedStringHeaders = $archive->locateName('xl/sharedStrings.xml') === false
                ? []
                : $this->sharedStringHeaders($path);

            $candidates = [];
            $worksheetSummaries = [];

            foreach ($worksheets as $worksheetName => $worksheetPath) {
                $summary = $this->scanWorksheet($path, $worksheetName, $worksheetPath, $sharedStringHeaders);
                $worksheetSummaries[] = $summary['summary'];

                if ($summary['candidate'] !== null) {
                    $candidates[] = $summary['candidate'];
                }
            }

            return [
                'candidates' => $candidates,
                'worksheets' => $worksheetSummaries,
            ];
        } finally {
            $archive->close();
        }
    }

    /**
     * @return array<string, string>
     */
    private function worksheetEntries(string $path): array
    {
        $relationshipIds = [];
        $reader = $this->openXmlEntry($path, 'xl/_rels/workbook.xml.rels');

        try {
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'Relationship') {
                    continue;
                }

                $relationshipIds[$reader->getAttribute('Id')] = $reader->getAttribute('Target');
            }
        } finally {
            $reader->close();
        }

        $worksheets = [];
        $reader = $this->openXmlEntry($path, 'xl/workbook.xml');

        try {
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'sheet') {
                    continue;
                }

                $name = $reader->getAttribute('name');
                $relationshipId = $reader->getAttributeNs(
                    'id',
                    'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                );
                $target = $relationshipIds[$relationshipId] ?? null;

                if (! is_string($name) || ! is_string($target)) {
                    continue;
                }

                $worksheets[$name] = $this->normalizeWorksheetPath($target);
            }
        } finally {
            $reader->close();
        }

        return $worksheets;
    }

    private function normalizeWorksheetPath(string $target): string
    {
        $target = str_replace('\\', '/', $target);
        $parts = [];

        foreach (explode('/', str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    /**
     * @return array<int, string>
     */
    private function sharedStringHeaders(string $path): array
    {
        $headers = [];
        $index = 0;
        $itemDepth = null;
        $textDepth = null;
        $text = '';
        $reader = $this->openXmlEntry($path, 'xl/sharedStrings.xml');

        try {
            while ($reader->read()) {
                if ($itemDepth === null && $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                    if ($reader->isEmptyElement) {
                        $index++;
                    } else {
                        $itemDepth = $reader->depth;
                        $text = '';
                    }

                    continue;
                }

                if ($itemDepth === null) {
                    continue;
                }

                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't') {
                    if ($reader->isEmptyElement) {
                        continue;
                    }

                    $textDepth = $reader->depth;

                    continue;
                }

                if ($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA) {
                    if ($textDepth !== null) {
                        $text .= $reader->value;
                    }

                    continue;
                }

                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 't') {
                    $textDepth = null;

                    continue;
                }

                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'si' && $reader->depth === $itemDepth) {
                    $header = trim($text);
                    if (in_array($header, self::HEADERS, true)) {
                        $headers[$index] = $header;
                    }

                    $index++;
                    $itemDepth = null;
                    $textDepth = null;
                }
            }
        } finally {
            $reader->close();
        }

        return $headers;
    }

    /**
     * @param  array<int, string>  $sharedStringHeaders
     * @return array{candidate: array<string, mixed>|null, summary: array<string, mixed>}
     */
    private function scanWorksheet(string $path, string $name, string $worksheetPath, array $sharedStringHeaders): array
    {
        $headerRows = [];
        $duplicateHeaderRows = [];
        $duplicateHeaderWarnings = [];
        $detectedColumns = 0;
        $dataRows = 0;
        $headerRow = null;
        $rowNumber = null;
        $rowHeaders = [];
        $rowHasContent = false;
        $cell = null;
        $capture = null;
        $captureDepth = null;
        $reader = $this->openXmlEntry($path, $worksheetPath);

        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'row') {
                    $rowNumber = (int) $reader->getAttribute('r');
                    $rowHeaders = [];
                    $rowHasContent = false;

                    continue;
                }

                if ($rowNumber === null) {
                    continue;
                }

                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'c') {
                    $cell = [
                        'reference' => $reader->getAttribute('r'),
                        'type' => $reader->getAttribute('t'),
                        'formula' => false,
                        'value' => '',
                        'inline' => '',
                    ];

                    if ($reader->isEmptyElement) {
                        $this->consumeCell($cell, $rowHeaders, $rowHasContent, $sharedStringHeaders);
                        $cell = null;
                    }

                    continue;
                }

                if ($cell !== null && $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'f') {
                    $cell['formula'] = true;

                    continue;
                }

                if ($cell !== null && $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'v') {
                    if (! $reader->isEmptyElement) {
                        $capture = 'value';
                        $captureDepth = $reader->depth;
                    }

                    continue;
                }

                if ($cell !== null && $reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't' && $cell['type'] === 'inlineStr') {
                    if (! $reader->isEmptyElement) {
                        $capture = 'inline';
                        $captureDepth = $reader->depth;
                    }

                    continue;
                }

                if (($reader->nodeType === XMLReader::TEXT || $reader->nodeType === XMLReader::CDATA)
                    && $cell !== null
                    && $capture !== null) {
                    $cell[$capture] .= $reader->value;

                    continue;
                }

                if ($reader->nodeType === XMLReader::END_ELEMENT && in_array($reader->localName, ['v', 't'], true)) {
                    if ($captureDepth === $reader->depth) {
                        $capture = null;
                        $captureDepth = null;
                    }

                    continue;
                }

                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'c' && $cell !== null) {
                    $this->consumeCell($cell, $rowHeaders, $rowHasContent, $sharedStringHeaders);
                    $cell = null;
                    $capture = null;
                    $captureDepth = null;

                    continue;
                }

                if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row') {
                    $foundHeaders = count($rowHeaders);
                    $detectedColumns = max($detectedColumns, $foundHeaders);
                    $duplicates = array_keys(array_filter(
                        $rowHeaders,
                        static fn (array $columns): bool => count($columns) > 1,
                    ));

                    if ($duplicates !== []) {
                        $duplicateHeaderWarnings[] = [
                            'row' => $rowNumber,
                            'headers' => $duplicates,
                        ];

                        if ($foundHeaders === count(self::HEADERS)) {
                            $duplicateHeaderRows[] = [
                                'row' => $rowNumber,
                                'headers' => $duplicates,
                            ];
                        }
                    } elseif ($foundHeaders === count(self::HEADERS)) {
                        $headerRows[] = [
                            'row' => $rowNumber,
                            'columns' => array_map(
                                static fn (array $columns): int => $columns[0],
                                $rowHeaders,
                            ),
                        ];
                    } elseif ($headerRow !== null && $rowNumber > $headerRow && $rowHasContent) {
                        $dataRows++;
                    }

                    if ($headerRow === null && $foundHeaders === count(self::HEADERS) && $duplicates === []) {
                        $headerRow = $rowNumber;
                    }

                    $rowNumber = null;
                }
            }
        } finally {
            $reader->close();
        }

        $warnings = [];
        $candidate = null;

        foreach ($duplicateHeaderWarnings as $duplicate) {
            $warnings[] = 'Row '.$duplicate['row'].' contains duplicate required header(s): '.implode(', ', $duplicate['headers']).'.';
        }

        if (count($headerRows) > 1) {
            $warnings[] = 'Multiple complete header rows were detected; this worksheet is ambiguous.';
        } elseif (count($headerRows) === 1 && $duplicateHeaderRows === []) {
            $detectedHeader = $headerRows[0];
            $candidate = [
                'worksheet_name' => $name,
                'header_row' => $detectedHeader['row'],
                'column_indexes' => $detectedHeader['columns'],
                'estimated_records' => $dataRows,
                'required_columns_detected' => count(self::HEADERS),
                'warnings' => [],
            ];
        } elseif ($headerRows === []) {
            $warnings[] = 'No row contains all six required headers exactly once.';
        }

        if ($candidate !== null) {
            $summary = [
                'worksheet_name' => $name,
                'header_row' => $candidate['header_row'],
                'estimated_records' => $candidate['estimated_records'],
                'required_columns_detected' => $candidate['required_columns_detected'],
                'warnings' => [],
            ];
        } else {
            $summary = [
                'worksheet_name' => $name,
                'header_row' => null,
                'estimated_records' => 0,
                'required_columns_detected' => $detectedColumns,
                'warnings' => $warnings,
            ];
        }

        return ['candidate' => $candidate, 'summary' => $summary];
    }

    /**
     * @param  array<string, mixed>  $cell
     * @param  array<string, array<int, int>>  $rowHeaders
     * @param  array<int, string>  $sharedStringHeaders
     */
    private function consumeCell(array $cell, array &$rowHeaders, bool &$rowHasContent, array $sharedStringHeaders): void
    {
        $type = $cell['type'];
        $value = $cell['value'];
        $text = $type === 'inlineStr' ? $cell['inline'] : $value;
        $hasContent = trim($text) !== '';

        if ($type === 's') {
            $sharedStringIndex = (int) $value;
            $hasContent = $value !== '';
            $header = $sharedStringHeaders[$sharedStringIndex] ?? null;
        } elseif ($type === 'inlineStr' || $type === 'str') {
            $header = trim($text);
        } else {
            $header = null;
        }

        if ($hasContent) {
            $rowHasContent = true;
        }

        if ($cell['formula'] || ! is_string($cell['reference']) || ! in_array($header, self::HEADERS, true)) {
            return;
        }

        if (! preg_match('/^([A-Z]+)[0-9]+$/', $cell['reference'], $matches)) {
            return;
        }

        $rowHeaders[$header][] = Coordinate::columnIndexFromString($matches[1]);
    }

    private function openXmlEntry(string $path, string $entry): XMLReader
    {
        $reader = new XMLReader;
        $uri = 'zip://'.$path.'#'.$entry;

        if (! $reader->open($uri, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw ValidationException::withMessages([
                'file' => 'The workbook contains unreadable worksheet data.',
            ]);
        }

        return $reader;
    }
}
