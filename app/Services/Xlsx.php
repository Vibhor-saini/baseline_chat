<?php

namespace App\Services;

use DateTimeInterface;

/**
 * Writes a plain Excel file: a bold first row that stays in view, real dates and
 * numbers. Made by hand, because PHP's zip extension is often switched off.
 */
class Xlsx
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";

    /** @param array<string, list<list<string|int|float|DateTimeInterface|null>>> $sheets name => rows, the first row is the heading */
    public static function make(array $sheets): string
    {
        $list = $links = $types = '';
        $files = [];
        $n = 0;
        foreach ($sheets as $name => $rows) {
            $n++;
            $list  .= '<sheet name="' . self::text($name) . "\" sheetId=\"$n\" r:id=\"rId$n\"/>";
            $links .= "<Relationship Id=\"rId$n\" Type=\"" . self::REL . "/worksheet\" Target=\"worksheets/sheet$n.xml\"/>";
            $types .= "<Override PartName=\"/xl/worksheets/sheet$n.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $files["xl/worksheets/sheet$n.xml"] = self::sheet($rows);
        }
        $styles = $n + 1;
        $rels   = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';

        return self::zip([
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . "$types</Types>",
            '_rels/.rels' => $rels . '<Relationship Id="rId1" Type="' . self::REL . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
            'xl/workbook.xml' => '<workbook xmlns="' . self::NS . '" xmlns:r="' . self::REL . "\"><sheets>$list</sheets></workbook>",
            'xl/_rels/workbook.xml.rels' => "$rels$links<Relationship Id=\"rId$styles\" Type=\"" . self::REL . '/styles" Target="styles.xml"/></Relationships>',
            // Styles: 0 text, 1 heading, 2 date
            'xl/styles.xml' => '<styleSheet xmlns="' . self::NS . '"><numFmts count="1"><numFmt numFmtId="164" formatCode="dd\ mmm\ yyyy"/></numFmts>'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
                . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment horizontal="left" vertical="top"/></xf></cellXfs></styleSheet>',
        ] + $files);
    }

    private static function sheet(array $rows): string
    {
        $widths = [];
        $body   = '';
        foreach (array_values($rows) as $r => $row) {
            $body .= '<row r="' . ($r + 1) . '">';
            foreach (array_values($row) as $c => $value) {
                $isDate     = $value instanceof DateTimeInterface;
                $widths[$c] = max($widths[$c] ?? 8, $isDate ? 12 : min(50, mb_strlen((string) $value) + 2));
                if ($value === null || $value === '') continue;

                $at    = self::column($c) . ($r + 1);
                $style = $r === 0 ? 1 : ($isDate ? 2 : 0);
                // Excel counts the days since 30 December 1899
                if ($isDate) $value = (int) (gmmktime(0, 0, 0, (int) $value->format('n'), (int) $value->format('j'), (int) $value->format('Y')) / 86400) + 25569;
                $body .= is_string($value)
                    ? "<c r=\"$at\" s=\"$style\" t=\"inlineStr\"><is><t xml:space=\"preserve\">" . self::text($value) . '</t></is></c>'
                    : "<c r=\"$at\" s=\"$style\"><v>" . json_encode($value) . '</v></c>';
            }
            $body .= '</row>';
        }
        $cols = '';
        foreach ($widths as $c => $width) $cols .= '<col min="' . ($c + 1) . '" max="' . ($c + 1) . "\" width=\"$width\" customWidth=\"1\"/>";

        return '<worksheet xmlns="' . self::NS . '"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . ($cols ? "<cols>$cols</cols>" : '') . "<sheetData>$body</sheetData></worksheet>";
    }

    /** 0 => A, 25 => Z, 26 => AA */
    private static function column(int $i): string
    {
        return ($i > 25 ? self::column(intdiv($i, 26) - 1) : '') . chr(65 + $i % 26);
    }

    /** Safe inside XML, without the characters XML cannot hold. */
    private static function text(string $text): string
    {
        return htmlspecialchars(preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($text)), ENT_XML1 | ENT_QUOTES);
    }

    /** A zip file with its files stored as they are. */
    private static function zip(array $files): string
    {
        $out = $index = '';
        foreach ($files as $name => $xml) {
            $xml   = self::HEAD . $xml;
            $size  = strlen($xml);
            // version, flags, method (stored), time, date (1 Jan 1980), checksum, sizes, name length, extra length
            $about = pack('v5V3v2', 20, 0, 0, 0, 33, crc32($xml), $size, $size, strlen($name), 0);
            $index .= "PK\x01\x02" . pack('v', 20) . $about . pack('v3V2', 0, 0, 0, 0, strlen($out)) . $name;
            $out   .= "PK\x03\x04" . $about . $name . $xml;
        }

        return $out . $index . "PK\x05\x06" . pack('v4V2v', 0, 0, count($files), count($files), strlen($index), strlen($out), 0);
    }
}
