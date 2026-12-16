<?php

namespace App\Letters;

use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\Footer;
use PhpOffice\PhpWord\Element\Header;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Converter;
use PhpOffice\PhpWord\Style\ListItem;

/**
 * Kyle, 2026-12-14: the application form as a Word document (.docx), the
 * vendor's Export. It is the application form only: the letter and its
 * Quotation Comparison annex, built from the same RequestLetter::data() as the
 * PDF (letters/request lays out the same strings). No uploaded documents are
 * appended or listed. The vendor signs it and uploads the signed copy as a PDF.
 */
final class RequestLetterWord
{
    private const FONT = 'Times New Roman';

    private const SIZE = 11;

    private const TABLE = ['borderSize' => 6, 'borderColor' => '000000', 'cellMargin' => 60];

    private const HEAD_CELL = ['bgColor' => 'E6E6E6'];

    /** The Quotation Comparison columns, as letters/partials/annex prints them. */
    public const ANNEX_HEADINGS = ['No.', 'Supplier', 'Qty (Bid)', 'Unit Price', 'Subtotal', 'VAT', 'Total Price', 'Ex Stock', 'Lead Time (Days)', 'Brand', 'Manufacturer', 'Country of Origin', 'Country of Manufacture', 'Remarks'];

    /** @param  array<string, mixed>  $letter  RequestLetter::data() */
    public function __construct(private readonly array $letter) {}

    /** The .docx bytes. */
    public function bytes(): string
    {
        // The strings are plain text (names, notes as typed): PhpWord escapes them.
        Settings::setOutputEscapingEnabled(true);

        $word = new PhpWord;
        $word->setDefaultFontName(self::FONT);
        $word->setDefaultFontSize(self::SIZE);
        $word->setDefaultParagraphStyle(['spaceAfter' => Converter::pointToTwip(6)]);
        $word->getDocInfo()->setTitle((string) $this->letter['subject']);

        $section = $word->addSection($this->page('portrait', RequestLetter::LEFT_MARGIN));
        $this->furniture($section, true);
        $this->letter($section);

        if ($this->letter['annex']) {
            $annex = $word->addSection($this->page('landscape', 54));
            $this->furniture($annex, false);
            $this->annex($annex);
        }

        $path = tempnam(sys_get_temp_dir(), 'letter-docx-');
        try {
            IOFactory::createWriter($word, 'Word2007')->save($path);

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /** @return array<string, mixed> */
    private function page(string $orientation, int $left): array
    {
        $letterSize = config('procurement.letter.paper', 'letter') !== 'a4';

        return [
            'orientation' => $orientation,
            'paperSize' => $letterSize ? 'Letter' : 'A4',
            'marginTop' => Converter::pointToTwip(54),
            'marginRight' => Converter::pointToTwip(54),
            'marginBottom' => Converter::pointToTwip(64),
            'marginLeft' => Converter::pointToTwip($left),
        ];
    }

    /** The footer on every page; the running header from page 2 of the letter (every annex page). */
    private function furniture(Section $section, bool $firstPageBare): void
    {
        $header = 'Page {PAGE} – '.$this->letter['running_header'];
        $footer = (string) $this->letter['footer'];

        $section->addHeader(Header::AUTO)->addPreserveText($header, ['size' => 9]);
        if ($footer !== '') {
            $section->addFooter(Footer::AUTO)->addText($footer, ['size' => 8, 'color' => '555555'], ['alignment' => 'center']);
        }

        if ($firstPageBare) {
            $section->addHeader(Header::FIRST);
            if ($footer !== '') {
                $section->addFooter(Footer::FIRST)->addText($footer, ['size' => 8, 'color' => '555555'], ['alignment' => 'center']);
            }
        }
    }

    private function letter(Section $section): void
    {
        $l = $this->letter;
        $tight = ['spaceAfter' => 0];

        $section->addText((string) $l['template_line'], ['size' => 9, 'color' => '555555'], ['spaceAfter' => Converter::pointToTwip(12)]);
        $section->addText((string) $l['date']);
        foreach ($l['recipient'] as $line) {
            $section->addText((string) $line, null, $tight);
        }
        $section->addTextBreak();
        $section->addText((string) $l['salutation']);
        $section->addText((string) $l['subject'], ['bold' => true]);

        if ($l['plain']) {
            $this->blocks($section, $l['body']);
        } else {
            foreach ($l['sections'] as $s) {
                $section->addText($s['number'].'. '.$s['title'], ['bold' => true, 'size' => 12], ['spaceBefore' => Converter::pointToTwip(10), 'keepNext' => true]);
                $this->blocks($section, $s['blocks']);
            }
        }

        $section->addTextBreak();
        if (! $l['plain']) {
            $section->addText('Submitted for your consideration and approval.');
        }
        $section->addText('Yours faithfully,');
        $section->addText((string) $l['close']['organisation'], ['bold' => true]);
        // Room for the signature.
        $section->addTextBreak(3);
        foreach (['name', 'title', 'division'] as $key) {
            if ($l['close'][$key]) {
                $section->addText((string) $l['close'][$key], null, $tight);
            }
        }
    }

    /** @param  list<array<string, mixed>>  $blocks  as letters/partials/blocks */
    private function blocks(AbstractContainer $container, array $blocks): void
    {
        foreach ($blocks as $block) {
            switch ($block['type']) {
                case 'p':
                    $container->addText((string) $block['text'], null, ['alignment' => 'both']);
                    break;
                case 'list':
                    foreach ($block['items'] as $item) {
                        $container->addListItem((string) $item, 0, null, ['listType' => ListItem::TYPE_NUMBER]);
                    }
                    break;
                case 'bullets':
                    foreach ($block['items'] as $item) {
                        $container->addListItem((string) $item, 0, null, ['listType' => ListItem::TYPE_BULLET_FILLED]);
                    }
                    break;
                case 'table':
                    $this->table($container, $block['head'], $block['rows'], 10);
                    break;
                case 'subsection':
                    $container->addText(trim($block['number'].' '.$block['title']), ['bold' => true], ['keepNext' => true]);
                    $this->blocks($container, $block['blocks']);
                    break;
            }
        }
    }

    /**
     * @param  list<string>  $head
     * @param  list<list<string|null>>  $rows
     * @param  list<bool>  $highlight  per row: the recommended quotation
     */
    private function table(AbstractContainer $container, array $head, array $rows, int $size, array $highlight = []): void
    {
        $table = $container->addTable(self::TABLE + ['width' => 100 * 50, 'unit' => 'pct']);
        $text = ['size' => $size];

        $table->addRow(null, ['tblHeader' => true]);
        foreach ($head as $heading) {
            $table->addCell(null, self::HEAD_CELL)->addText((string) $heading, $text + ['bold' => true], ['spaceAfter' => 0]);
        }
        foreach ($rows as $i => $row) {
            $table->addRow(null, ['cantSplit' => true]);
            $cell = ($highlight[$i] ?? false) ? ['bgColor' => 'FFF2CC'] : [];
            foreach ($row as $value) {
                $table->addCell(null, $cell)->addText((string) $value, $text, ['spaceAfter' => 0]);
            }
        }
        $container->addTextBreak();
    }

    private function annex(Section $section): void
    {
        $annex = $this->letter['annex'];

        $section->addText('Quotation Comparison', ['bold' => true, 'size' => 12]);
        $header = $section->addTable(self::TABLE);
        foreach ($annex['header'] as [$label, $value]) {
            $header->addRow();
            $header->addCell(Converter::pointToTwip(130), self::HEAD_CELL)->addText((string) $label, ['bold' => true, 'size' => 9], ['spaceAfter' => 0]);
            $header->addCell(Converter::pointToTwip(380))->addText((string) $value, ['size' => 9], ['spaceAfter' => 0]);
        }
        $section->addTextBreak();

        $this->table(
            $section,
            self::ANNEX_HEADINGS,
            array_map(fn (array $row) => $row['cells'], $annex['rows']),
            8,
            array_map(fn (array $row) => (bool) $row['recommended'], $annex['rows']),
        );
    }
}
