<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use SimpleXMLElement;
use ZipArchive;

class SpreadsheetService
{
    private const MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * Parse an uploaded CSV or XLSX file into a 2D array of rows and trimmed string cells.
     *
     * @return array<int, array<int, string>>
     */
    public function parse(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $path = $file->getRealPath();

        if ($path === false || ! is_file($path)) {
            throw new InvalidArgumentException('Uploaded spreadsheet file could not be read.');
        }

        return match ($extension) {
            'csv', 'txt' => $this->parseCsv($path),
            'xlsx' => $this->parseXlsx($path),
            default => throw new InvalidArgumentException('Unsupported file format. Please upload a .csv or .xlsx file.'),
        };
    }

    /**
     * Build a binary .xlsx spreadsheet from a 2D array of string rows.
     *
     * @param  array<int, array<int, string>>  $rows
     */
    public function buildXlsx(array $rows, string $sheetTitle = 'Students'): string
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'advancesms_xlsx_');

        if ($tempPath === false) {
            throw new InvalidArgumentException('Unable to allocate temporary file for Excel generation.');
        }

        $zip = new ZipArchive;
        if ($zip->open($tempPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($tempPath);

            throw new InvalidArgumentException('Unable to create Excel archive.');
        }

        $safeTitle = htmlspecialchars(mb_substr($sheetTitle, 0, 31), ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $zip->addFromString('[Content_Types].xml', $this->contentTypesXml());
        $zip->addFromString('_rels/.rels', $this->rootRelsXml());
        $zip->addFromString('xl/workbook.xml', $this->workbookXml($safeTitle));
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelsXml());
        $zip->addFromString('xl/styles.xml', $this->stylesXml());
        $zip->addFromString('xl/worksheets/sheet1.xml', $this->worksheetXml($rows));
        $zip->close();

        $binary = file_get_contents($tempPath);
        @unlink($tempPath);

        if ($binary === false) {
            throw new InvalidArgumentException('Unable to read generated Excel archive.');
        }

        return $binary;
    }

    /**
     * Convert an Excel numeric date serial (1900 date system) to Y-m-d if applicable.
     */
    public function parseDateValue(string $value): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (is_numeric($trimmed)) {
            $serial = (float) $trimmed;
            if ($serial > 1 && $serial < 100000) {
                $unixDays = (int) floor($serial) - 25569;

                return gmdate('Y-m-d', $unixDays * 86400);
            }
        }

        $timestamp = strtotime($trimmed);

        return $timestamp !== false ? date('Y-m-d', $timestamp) : null;
    }

    /**
     * @return array<int, array<int, string>>
     */
    protected function parseCsv(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new InvalidArgumentException('Unable to read uploaded CSV file.');
        }

        // Strip UTF-8 BOM if present
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }

        $delimiter = $this->detectCsvDelimiter($raw);

        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new InvalidArgumentException('Unable to open temporary stream for CSV parsing.');
        }

        fwrite($handle, $raw);
        rewind($handle);

        $rows = [];
        while (($data = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
            $cells = array_map(static fn (?string $cell): string => trim((string) $cell), $data);
            if ($this->rowHasContent($cells)) {
                $rows[] = $cells;
            }
        }

        fclose($handle);

        return $rows;
    }

    /**
     * @return array<int, array<int, string>>
     */
    protected function parseXlsx(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('The uploaded Excel (.xlsx) file appears to be invalid or corrupted.');
        }

        try {
            $sharedStrings = $this->readSharedStrings($zip);
            $sheetPath = $this->resolveFirstWorksheetPath($zip);
            $sheetXml = $zip->getFromName($sheetPath);

            if ($sheetXml === false) {
                throw new InvalidArgumentException('No readable worksheet was found in the uploaded Excel file.');
            }

            $sheet = $this->loadXml($sheetXml);
            $mainNs = $this->detectNamespace($sheet);
            $sheetData = $mainNs !== '' ? $sheet->children($mainNs)->sheetData : $sheet->sheetData;

            if (! $sheetData) {
                return [];
            }

            $rows = [];
            $rowNodes = $mainNs !== '' ? $sheetData->children($mainNs)->row : $sheetData->row;

            foreach ($rowNodes as $rowNode) {
                $rowCells = [];
                $nextColIndex = 0;
                $cellNodes = $mainNs !== '' ? $rowNode->children($mainNs)->c : $rowNode->c;

                foreach ($cellNodes as $cellNode) {
                    $attrs = $cellNode->attributes();
                    $cellRef = isset($attrs['r']) ? (string) $attrs['r'] : '';
                    $cellType = isset($attrs['t']) ? (string) $attrs['t'] : '';

                    if ($cellRef !== '' && preg_match('/^([A-Z]+)/i', $cellRef, $matches) === 1) {
                        $colIndex = $this->columnLettersToIndex(strtoupper($matches[1]));
                    } else {
                        $colIndex = $nextColIndex;
                    }

                    while ($nextColIndex < $colIndex) {
                        $rowCells[] = '';
                        $nextColIndex++;
                    }

                    $rowCells[$colIndex] = trim($this->extractXlsxCellValue($cellNode, $cellType, $mainNs, $sharedStrings));
                    $nextColIndex = $colIndex + 1;
                }

                if ($this->rowHasContent($rowCells)) {
                    $rows[] = $rowCells;
                }
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<int, string>
     */
    protected function readSharedStrings(ZipArchive $zip): array
    {
        $xmlContent = $zip->getFromName('xl/sharedStrings.xml');
        if ($xmlContent === false) {
            return [];
        }

        $xml = $this->loadXml($xmlContent);
        $mainNs = $this->detectNamespace($xml);
        $items = $mainNs !== '' ? $xml->children($mainNs)->si : $xml->si;

        $strings = [];
        foreach ($items as $si) {
            $strings[] = $this->extractTextFromContainer($si, $mainNs);
        }

        return $strings;
    }

    protected function resolveFirstWorksheetPath(ZipArchive $zip): string
    {
        $workbookContent = $zip->getFromName('xl/workbook.xml');
        $relsContent = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbookContent !== false && $relsContent !== false) {
            $workbook = $this->loadXml($workbookContent);
            $mainNs = $this->detectNamespace($workbook);
            $sheetsContainer = $mainNs !== '' ? $workbook->children($mainNs)->sheets : $workbook->sheets;

            if ($sheetsContainer) {
                $sheetNodes = $mainNs !== '' ? $sheetsContainer->children($mainNs)->sheet : $sheetsContainer->sheet;
                foreach ($sheetNodes as $sheet) {
                    $relAttrs = $sheet->attributes(self::REL_NS);
                    $relId = isset($relAttrs['id']) ? (string) $relAttrs['id'] : '';

                    if ($relId === '') {
                        continue;
                    }

                    $rels = $this->loadXml($relsContent);
                    $relNs = $this->detectNamespace($rels);
                    $relationships = $relNs !== '' ? $rels->children($relNs)->Relationship : $rels->Relationship;

                    foreach ($relationships as $relationship) {
                        $attrs = $relationship->attributes();
                        if ((string) ($attrs['Id'] ?? '') === $relId) {
                            $target = ltrim((string) ($attrs['Target'] ?? ''), '/');
                            if (! str_starts_with($target, 'xl/')) {
                                $target = 'xl/'.ltrim($target, './');
                            }

                            if ($zip->locateName($target) !== false) {
                                return $target;
                            }
                        }
                    }
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /**
     * @param  array<int, string>  $sharedStrings
     */
    protected function extractXlsxCellValue(
        SimpleXMLElement $cellNode,
        string $cellType,
        string $mainNs,
        array $sharedStrings
    ): string {
        $children = $mainNs !== '' ? $cellNode->children($mainNs) : $cellNode;

        if ($cellType === 'inlineStr') {
            $isNode = $children->is;

            return $isNode ? $this->extractTextFromContainer($isNode, $mainNs) : '';
        }

        $value = isset($children->v) ? (string) $children->v : '';

        if ($cellType === 's') {
            $index = (int) $value;

            return $sharedStrings[$index] ?? '';
        }

        return $value;
    }

    protected function extractTextFromContainer(SimpleXMLElement $node, string $mainNs): string
    {
        $children = $mainNs !== '' ? $node->children($mainNs) : $node;

        if (isset($children->t)) {
            return (string) $children->t;
        }

        if (isset($children->r)) {
            $buffer = '';
            foreach ($children->r as $run) {
                $runChildren = $mainNs !== '' ? $run->children($mainNs) : $run;
                if (isset($runChildren->t)) {
                    $buffer .= (string) $runChildren->t;
                }
            }

            return $buffer;
        }

        return (string) $node;
    }

    protected function loadXml(string $xmlContent): SimpleXMLElement
    {
        $element = simplexml_load_string(
            $xmlContent,
            SimpleXMLElement::class,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );

        if (! $element instanceof SimpleXMLElement) {
            throw new InvalidArgumentException('Unable to parse Excel XML content.');
        }

        return $element;
    }

    protected function detectNamespace(SimpleXMLElement $element): string
    {
        $namespaces = $element->getNamespaces(false);

        if (isset($namespaces[''])) {
            return $namespaces[''];
        }

        $first = reset($namespaces);

        return is_string($first) ? $first : '';
    }

    protected function columnLettersToIndex(string $letters): int
    {
        $index = 0;
        $length = strlen($letters);

        for ($i = 0; $i < $length; $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - ord('A') + 1);
        }

        return max(0, $index - 1);
    }

    protected function indexToColumnLetters(int $index): string
    {
        $letters = '';
        $num = $index + 1;

        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letters = chr(65 + $mod).$letters;
            $num = (int) (($num - 1 - $mod) / 26);
        }

        return $letters;
    }

    protected function detectCsvDelimiter(string $raw): string
    {
        $firstLine = strtok($raw, "\r\n") ?: '';
        $candidates = [',', ';', "\t"];
        $bestDelimiter = ',';
        $bestCount = -1;

        foreach ($candidates as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $bestCount) {
                $bestCount = $count;
                $bestDelimiter = $candidate;
            }
        }

        return $bestDelimiter;
    }

    /**
     * @param  array<int, string>  $cells
     */
    protected function rowHasContent(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell !== '') {
                return true;
            }
        }

        return false;
    }

    protected function contentTypesXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
    <Default Extension="xml" ContentType="application/xml"/>
    <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
    <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
    <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
</Types>
XML;
    }

    protected function rootRelsXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>
XML;
    }

    protected function workbookXml(string $safeTitle): string
    {
        return sprintf(<<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="%s" xmlns:r="%s">
    <sheets>
        <sheet name="%s" sheetId="1" r:id="rId1"/>
    </sheets>
</workbook>
XML, self::MAIN_NS, self::REL_NS, $safeTitle);
    }

    protected function workbookRelsXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
    <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
</Relationships>
XML;
    }

    protected function stylesXml(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
    <fonts count="2">
        <font><sz val="11"/><name val="Calibri"/></font>
        <font><b/><sz val="11"/><name val="Calibri"/></font>
    </fonts>
    <fills count="2">
        <fill><patternFill patternType="none"/></fill>
        <fill><patternFill patternType="gray125"/></fill>
    </fills>
    <borders count="1">
        <border><left/><right/><top/><bottom/><diagonal/></border>
    </borders>
    <cellStyleXfs count="1">
        <xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>
    </cellStyleXfs>
    <cellXfs count="2">
        <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
        <xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>
    </cellXfs>
</styleSheet>
XML;
    }

    /**
     * @param  array<int, array<int, string>>  $rows
     */
    protected function worksheetXml(array $rows): string
    {
        $rowsXml = '';

        foreach (array_values($rows) as $rowIndex => $row) {
            $excelRow = $rowIndex + 1;
            $styleAttr = $rowIndex === 0 ? ' s="1"' : '';
            $cellsXml = '';

            foreach (array_values($row) as $colIndex => $cellValue) {
                $colRef = $this->indexToColumnLetters($colIndex).$excelRow;
                $escaped = htmlspecialchars((string) $cellValue, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $cellsXml .= "<c r=\"{$colRef}\" t=\"inlineStr\"{$styleAttr}><is><t>{$escaped}</t></is></c>";
            }

            $rowsXml .= "<row r=\"{$excelRow}\">{$cellsXml}</row>";
        }

        return sprintf(
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="%s"><sheetData>%s</sheetData></worksheet>',
            self::MAIN_NS,
            $rowsXml
        );
    }
}
