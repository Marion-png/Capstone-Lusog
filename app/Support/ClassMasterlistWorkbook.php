<?php

namespace App\Support;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\BorderWidth;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options as XlsxOptions;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * The CLASS MASTERLIST model (App\Support\ClassMasterlistTemplate), written
 * out as a workbook.
 *
 * One writer for every reader who downloads the form: the class adviser (the
 * blank form to fill in, or their own section filled) and the School Nurse
 * (any class, or every class at once, one sheet each). It used
 * to live inside AdviserController, which is how a second reader would have
 * ended up with a second copy of the layout.
 */
final class ClassMasterlistWorkbook
{
    /** Whether the spreadsheet library this needs is installed. */
    public static function available(): bool
    {
        return class_exists(XlsxWriter::class);
    }

    /**
     * Writes the model to a temporary .xlsx and returns its path.
     *
     * Column widths and merges are declared up front because OpenSpout takes
     * them as options rather than as calls on the sheet — the heading block and
     * the stacked header are merged cells, and a merge the writer never hears
     * about leaves the caption sitting in one narrow column.
     *
     * @param  array{rows: list<array{cells: list<string>, register: string}>, merges: list<array{0: int, 1: int, 2: int, 3: int}>, widths: list<int>, file_name: string}  $template
     */
    public static function write(array $template): string
    {
        return self::writeSheets([ClassMasterlistTemplate::SHEET_NAME => $template]);
    }

    /**
     * Several classes in one workbook, one sheet each, named by its class
     * ("GRADE 7 - MATIYAGA"): the all-sections download.
     *
     * @param  array<string, array{rows: list<array{cells: list<string>, register: string}>, merges: list<array{0: int, 1: int, 2: int, 3: int}>, widths: list<int>}>  $templates  class => its form
     */
    public static function writeAll(array $templates): string
    {
        $sheets = [];

        foreach ($templates as $class => $template) {
            $parts = explode(' / ', (string) $class, 2);
            $sheets[self::sheetName(ClassMasterlistTemplate::classLabel($parts[0], $parts[1] ?? ''), $sheets)] = $template;
        }

        return self::writeSheets($sheets !== [] ? $sheets : [ClassMasterlistTemplate::SHEET_NAME => [
            'rows' => [], 'merges' => [], 'widths' => ClassMasterlistTemplate::WIDTHS,
        ]]);
    }

    /**
     * Every cell is written as text, the LRN included: a twelve-digit LRN
     * written as a number would open in Excel as 1.00E+11.
     *
     * @param  array<string, array{rows: list<array{cells: list<string>, register: string}>, merges: list<array{0: int, 1: int, 2: int, 3: int}>, widths: list<int>}>  $sheets  sheet name => its form
     */
    private static function writeSheets(array $sheets): string
    {
        // tempnam() creates the file it names, so the reservation is released
        // before the writer claims the .xlsx path — otherwise every download
        // leaves an empty temp file behind.
        $reserved = tempnam(sys_get_temp_dir(), 'class-masterlist-');
        $path = $reserved.'.xlsx';
        @unlink($reserved);

        $options = new XlsxOptions;

        // Every sheet is the one form, so the widths are the form's.
        foreach (ClassMasterlistTemplate::WIDTHS as $column => $width) {
            $options->setColumnWidth((float) $width, $column + 1);
        }

        $index = 0;
        foreach ($sheets as $template) {
            foreach ($template['merges'] as [$left, $top, $right, $bottom]) {
                $options->mergeCells($left, $top, $right, $bottom, $index);
            }
            $index++;
        }

        $writer = new XlsxWriter($options);
        $writer->openToFile($path);

        $styles = self::styles();

        try {
            $first = true;
            foreach ($sheets as $name => $template) {
                $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
                $sheet->setName((string) $name);
                $first = false;

                foreach ($template['rows'] as $row) {
                    $style = $styles[$row['register']] ?? $styles[ClassMasterlistTemplate::R_PLAIN];

                    $writer->addRow(new Row(array_map(
                        static fn (string $value): Cell => self::text($value, $style),
                        $row['cells']
                    )));
                }
            }
        } finally {
            $writer->close();
        }

        return $path;
    }

    /**
     * A cell that is only ever text. Cell::fromValue() reads a value opening
     * with "=" as a formula, so a name typed as "=HYPERLINK(...)" would run
     * when the file is opened; a StringCell never does.
     */
    public static function text(string $value, ?Style $style = null): Cell
    {
        return $value === '' ? Cell::fromValue('', $style) : new StringCell($value, $style);
    }

    /**
     * A sheet name Excel accepts: at most 31 characters, none of : \ / ? * [ ],
     * and unique in the workbook.
     *
     * @param  array<string, mixed>  $taken
     */
    private static function sheetName(string $label, array $taken): string
    {
        $base = trim((string) preg_replace('/[:\\\\\/?*\[\]]+/', ' ', $label));
        $base = mb_substr($base !== '' ? $base : ClassMasterlistTemplate::SHEET_NAME, 0, 31);
        $name = $base;

        for ($n = 2; isset($taken[$name]); $n++) {
            $suffix = ' ('.$n.')';
            $name = mb_substr($base, 0, 31 - mb_strlen($suffix)).$suffix;
        }

        return $name;
    }

    /**
     * The registers the form is printed in.
     *
     * A hairline box, as on the printed sheet: the DepEd masterlist is a ruled
     * grid, and an unruled block of blank rows is not the same document — an
     * adviser cannot see where one learner's line ends and the next begins.
     *
     * @return array<string, Style>
     */
    private static function styles(): array
    {
        $box = static fn (): Border => new Border(
            new BorderPart(BorderName::TOP, width: BorderWidth::THIN),
            new BorderPart(BorderName::BOTTOM, width: BorderWidth::THIN),
            new BorderPart(BorderName::LEFT, width: BorderWidth::THIN),
            new BorderPart(BorderName::RIGHT, width: BorderWidth::THIN),
        );

        $centred = (new Style)->withCellAlignment(CellAlignment::CENTER);

        return [
            ClassMasterlistTemplate::R_SCHOOL => $centred->withFontBold(true)->withFontSize(12),
            ClassMasterlistTemplate::R_HEADING => $centred->withFontBold(true)->withFontSize(10),
            ClassMasterlistTemplate::R_CLASS => $centred->withFontBold(true)->withFontSize(10),
            ClassMasterlistTemplate::R_HEAD => $centred->withFontBold(true)->withFontSize(10)->withBorder($box()),
            ClassMasterlistTemplate::R_BAND => (new Style)->withFontBold(true)->withFontSize(10)->withBorder($box()),
            ClassMasterlistTemplate::R_LINE => (new Style)->withFontSize(10)->withBorder($box()),
            ClassMasterlistTemplate::R_PLAIN => new Style,
        ];
    }
}
