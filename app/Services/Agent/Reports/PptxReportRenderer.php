<?php

namespace App\Services\Agent\Reports;

use App\Services\Agent\Contracts\ReportRenderer;
use RuntimeException;
use ZipArchive;

/**
 * A report as a PowerPoint file, written here on ZipArchive (no presentation package: phpoffice/phppresentation cannot be
 * installed beside PhpSpreadsheet 5). The smallest valid PresentationML package: one master, one blank layout, one theme, and
 * slides of text boxes, native tables and PNG charts (ReportChartPng). A title slide, then per section a slide with its text and
 * one slide per slot (a long table goes on as many slides as it needs). Every value is escaped for XML here.
 */
class PptxReportRenderer implements ReportRenderer
{
    /** 16:9 in EMU. */
    public const WIDTH = 12192000;

    public const HEIGHT = 6858000;

    public const ROWS_PER_SLIDE = 12;

    protected const NS = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"';

    protected const REL_SLIDE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide';

    protected const REL_LAYOUT = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout';

    protected const REL_MASTER = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster';

    protected const REL_THEME = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme';

    protected const REL_IMAGE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image';

    /** @var list<array{xml: string, images: list<string>}> */
    protected array $slides = [];

    protected int $shapeId = 1;

    public function format(): string
    {
        return 'pptx';
    }

    public function extension(): string
    {
        return 'pptx';
    }

    public function mime(): string
    {
        return 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
    }

    public function render(array $document): string
    {
        $this->slides = [];
        $this->buildSlides($document);

        $path = tempnam(sys_get_temp_dir(), 'agentpptx');
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The presentation could not be written.');
        }

        try {
            $this->package($zip, $document);
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    // ------------------------------------------------------------------ slides

    protected function buildSlides(array $document): void
    {
        $meta = implode('   ', array_filter([
            $document['module'],
            $document['prepared_for'] !== '' ? 'Prepared for '.$document['prepared_for'] : null,
            $document['generated_at'],
        ]));
        $this->slide([
            $this->textBox(600000, 2200000, 11000000, 1300000, [[$document['title'], 3600, true]]),
            $this->textBox(600000, 3600000, 11000000, 600000, [[$meta, 1400, false]]),
            $document['personal'] ? $this->textBox(600000, 4400000, 11000000, 600000, [[$document['personal_note'], 1200, true]]) : '',
            $this->textBox(600000, 6000000, 11000000, 600000, [[$document['footer'], 1000, false]]),
        ]);

        foreach ($document['sections'] as $section) {
            $texts = array_values(array_filter($section['blocks'], fn ($b) => $b['type'] === 'text'));

            if ($texts !== []) {
                $paragraphs = [];

                foreach ($texts as $block) {
                    foreach (preg_split("/\n+/", $block['text']) as $line) {
                        $paragraphs[] = [$line, 1600, false];
                    }
                }

                $this->slide([$this->heading($section['heading']), $this->textBox(600000, 1300000, 11000000, 5200000, $paragraphs)]);
            }

            foreach ($section['blocks'] as $block) {
                if ($block['type'] !== 'text') {
                    $this->slotSlides($section['heading'], $block);
                }
            }
        }
    }

    protected function slotSlides(string $heading, array $block): void
    {
        $title = $this->heading($heading.': '.$block['title']);
        $notes = $block['notes'] === [] ? '' : $this->textBox(600000, 6150000, 11000000, 550000, array_map(fn ($n) => [(string) $n, 1000, false], $block['notes']));

        if ($block['cards'] !== []) {
            $rows = array_map(fn ($card) => [(string) ($card['label'] ?? ''), (string) ($card['value'] ?? '—'), (string) ($card['detail'] ?? '')], $block['cards']);
            $this->slide([$title, $this->table(['', 'Value', ''], $rows, 1300000), $notes]);
        }

        $png = ReportChartPng::png($block['chart']);

        if ($png !== null) {
            [$w, $h] = getimagesizefromstring($png) ?: [1200, 460];
            $cx = 11000000;
            $cy = (int) min(4700000, round($cx * $h / max(1, $w)));
            $this->slide([$title, $this->picture('rIdImg1', 600000, 1300000, $cx, $cy), $notes], [$png]);
        }

        if ($block['columns'] !== []) {
            $chunks = $block['rows'] === [] ? [[['Nothing to show.']]] : array_chunk($block['rows'], self::ROWS_PER_SLIDE);

            foreach ($chunks as $i => $rows) {
                $label = count($chunks) > 1 ? $this->heading($heading.': '.$block['title'].' ('.($i + 1).' of '.count($chunks).')') : $title;
                $this->slide([$label, $this->table($block['columns'], $rows, 1300000), $notes]);
            }
        }
    }

    /** @param  list<string>  $parts  shapes; @param  list<string>  $images  PNG bytes, referenced as rIdImg1.. */
    protected function slide(array $parts, array $images = []): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:sld '.self::NS.'><p:cSld><p:spTree>'
            .'<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            .'<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            .implode('', $parts)
            .'</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sld>';

        // Shape ids must be unique within a slide (a heading or notes box is reused on several slides): number them here.
        $next = 0;
        $xml = (string) preg_replace_callback('/<p:cNvPr id="\d+"/', function () use (&$next) {
            return '<p:cNvPr id="'.(++$next).'"';
        }, $xml);

        $this->slides[] = ['xml' => $xml, 'images' => $images];
    }

    protected function heading(string $text): string
    {
        return $this->textBox(600000, 350000, 11000000, 800000, [[$text, 2400, true]]);
    }

    /** @param  list<array{0: string, 1: int, 2: bool}>  $paragraphs  [text, size in 1/100 pt, bold] */
    protected function textBox(int $x, int $y, int $cx, int $cy, array $paragraphs): string
    {
        $id = ++$this->shapeId;
        $body = '';

        foreach ($paragraphs as [$text, $size, $bold]) {
            $body .= '<a:p><a:r><a:rPr lang="en-GB" sz="'.$size.'"'.($bold ? ' b="1"' : '').' dirty="0"/><a:t>'.self::x($text).'</a:t></a:r></a:p>';
        }

        return '<p:sp><p:nvSpPr><p:cNvPr id="'.$id.'" name="Text '.$id.'"/><p:cNvSpPr txBox="1"/><p:nvPr/></p:nvSpPr>'
            .'<p:spPr><a:xfrm><a:off x="'.$x.'" y="'.$y.'"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:noFill/></p:spPr>'
            .'<p:txBody><a:bodyPr wrap="square" rtlCol="0"><a:normAutofit/></a:bodyPr><a:lstStyle/>'.($body ?: '<a:p/>').'</p:txBody></p:sp>';
    }

    protected function picture(string $rel, int $x, int $y, int $cx, int $cy): string
    {
        $id = ++$this->shapeId;

        return '<p:pic><p:nvPicPr><p:cNvPr id="'.$id.'" name="Chart '.$id.'"/><p:cNvPicPr><a:picLocks noChangeAspect="1"/></p:cNvPicPr><p:nvPr/></p:nvPicPr>'
            .'<p:blipFill><a:blip r:embed="'.$rel.'"/><a:stretch><a:fillRect/></a:stretch></p:blipFill>'
            .'<p:spPr><a:xfrm><a:off x="'.$x.'" y="'.$y.'"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr></p:pic>';
    }

    /** A native table: a header row, then the rows (every cell text, escaped). */
    protected function table(array $columns, array $rows, int $y): string
    {
        $id = ++$this->shapeId;
        $count = max(1, count($columns));
        $width = 11000000;
        $colW = intdiv($width, $count);
        $rowH = 370000;
        $grid = str_repeat('<a:gridCol w="'.$colW.'"/>', $count);
        $tr = fn (array $cells, bool $head) => '<a:tr h="'.$rowH.'">'.implode('', array_map(
            fn ($cell) => '<a:tc><a:txBody><a:bodyPr/><a:lstStyle/><a:p><a:r><a:rPr lang="en-GB" sz="1100"'.($head ? ' b="1"' : '').' dirty="0"/><a:t>'.self::x((string) ($cell ?? '—')).'</a:t></a:r></a:p></a:txBody>'
                .'<a:tcPr><a:lnL w="6350"><a:solidFill><a:srgbClr val="B9C4D2"/></a:solidFill></a:lnL><a:lnR w="6350"><a:solidFill><a:srgbClr val="B9C4D2"/></a:solidFill></a:lnR>'
                .'<a:lnT w="6350"><a:solidFill><a:srgbClr val="B9C4D2"/></a:solidFill></a:lnT><a:lnB w="6350"><a:solidFill><a:srgbClr val="B9C4D2"/></a:solidFill></a:lnB>'
                .'<a:solidFill><a:srgbClr val="'.($head ? 'EDF2F7' : 'FFFFFF').'"/></a:solidFill></a:tcPr></a:tc>',
            array_pad(array_slice(array_values($cells), 0, $count), $count, ''),
        )).'</a:tr>';

        $body = $tr($columns, true);

        foreach ($rows as $row) {
            $body .= $tr($row, false);
        }

        return '<p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="'.$id.'" name="Table '.$id.'"/><p:cNvGraphicFramePr><a:graphicFrameLocks noGrp="1"/></p:cNvGraphicFramePr><p:nvPr/></p:nvGraphicFramePr>'
            .'<p:xfrm><a:off x="600000" y="'.$y.'"/><a:ext cx="'.$width.'" cy="'.($rowH * (count($rows) + 1)).'"/></p:xfrm>'
            .'<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/table"><a:tbl><a:tblPr firstRow="1"/><a:tblGrid>'.$grid.'</a:tblGrid>'.$body.'</a:tbl></a:graphicData></a:graphic></p:graphicFrame>';
    }

    // ------------------------------------------------------------------ package

    protected function package(ZipArchive $zip, array $document): void
    {
        $overrides = '';
        $presentationRels = '<Relationship Id="rId1" Type="'.self::REL_MASTER.'" Target="slideMasters/slideMaster1.xml"/>'
            .'<Relationship Id="rId2" Type="'.self::REL_THEME.'" Target="theme/theme1.xml"/>';
        $slideIds = '';
        $image = 0;

        foreach ($this->slides as $i => $slide) {
            $n = $i + 1;
            $zip->addFromString('ppt/slides/slide'.$n.'.xml', $slide['xml']);
            $rels = '<Relationship Id="rId1" Type="'.self::REL_LAYOUT.'" Target="../slideLayouts/slideLayout1.xml"/>';

            foreach ($slide['images'] as $k => $png) {
                $image++;
                $zip->addFromString('ppt/media/image'.$image.'.png', $png);
                $rels .= '<Relationship Id="rIdImg'.($k + 1).'" Type="'.self::REL_IMAGE.'" Target="../media/image'.$image.'.png"/>';
            }

            $zip->addFromString('ppt/slides/_rels/slide'.$n.'.xml.rels', self::rels($rels));
            $overrides .= '<Override PartName="/ppt/slides/slide'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/>';
            $presentationRels .= '<Relationship Id="rId'.($n + 2).'" Type="'.self::REL_SLIDE.'" Target="slides/slide'.$n.'.xml"/>';
            $slideIds .= '<p:sldId id="'.(255 + $n).'" r:id="rId'.($n + 2).'"/>';
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Default Extension="png" ContentType="image/png"/>'
            .'<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/>'
            .'<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideMaster+xml"/>'
            .'<Override PartName="/ppt/slideLayouts/slideLayout1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideLayout+xml"/>'
            .'<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>'
            .'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            .'<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            .$overrides.'</Types>');

        $zip->addFromString('_rels/.rels', self::rels(
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
        ));

        $zip->addFromString('docProps/core.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<dc:title>'.self::x($document['title']).'</dc:title><dc:creator>GWL ERP</dc:creator>'
            .'<dcterms:created xsi:type="dcterms:W3CDTF">'.gmdate('Y-m-d\TH:i:s\Z').'</dcterms:created></cp:coreProperties>');
        $zip->addFromString('docProps/app.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"><Application>GWL ERP</Application><Slides>'.count($this->slides).'</Slides></Properties>');

        $zip->addFromString('ppt/presentation.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:presentation '.self::NS.' saveSubsetFonts="1">'
            .'<p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="rId1"/></p:sldMasterIdLst>'
            .'<p:sldIdLst>'.$slideIds.'</p:sldIdLst>'
            .'<p:sldSz cx="'.self::WIDTH.'" cy="'.self::HEIGHT.'"/><p:notesSz cx="6858000" cy="9144000"/></p:presentation>');
        $zip->addFromString('ppt/_rels/presentation.xml.rels', self::rels($presentationRels));

        $zip->addFromString('ppt/slideMasters/slideMaster1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:sldMaster '.self::NS.'><p:cSld><p:bg><p:bgRef idx="1001"><a:schemeClr val="bg1"/></p:bgRef></p:bg><p:spTree>'
            .'<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            .'<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            .'</p:spTree></p:cSld>'
            .'<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>'
            .'<p:sldLayoutIdLst><p:sldLayoutId id="2147483649" r:id="rId1"/></p:sldLayoutIdLst>'
            .'<p:txStyles><p:titleStyle><a:lvl1pPr><a:defRPr sz="3200"/></a:lvl1pPr></p:titleStyle><p:bodyStyle><a:lvl1pPr><a:defRPr sz="1800"/></a:lvl1pPr></p:bodyStyle><p:otherStyle><a:lvl1pPr><a:defRPr sz="1800"/></a:lvl1pPr></p:otherStyle></p:txStyles>'
            .'</p:sldMaster>');
        $zip->addFromString('ppt/slideMasters/_rels/slideMaster1.xml.rels', self::rels(
            '<Relationship Id="rId1" Type="'.self::REL_LAYOUT.'" Target="../slideLayouts/slideLayout1.xml"/>'
            .'<Relationship Id="rId2" Type="'.self::REL_THEME.'" Target="../theme/theme1.xml"/>'
        ));

        $zip->addFromString('ppt/slideLayouts/slideLayout1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<p:sldLayout '.self::NS.' type="blank" preserve="1"><p:cSld name="Blank"><p:spTree>'
            .'<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            .'<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            .'</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sldLayout>');
        $zip->addFromString('ppt/slideLayouts/_rels/slideLayout1.xml.rels', self::rels(
            '<Relationship Id="rId1" Type="'.self::REL_MASTER.'" Target="../slideMasters/slideMaster1.xml"/>'
        ));

        $zip->addFromString('ppt/theme/theme1.xml', self::theme());
    }

    protected static function rels(string $inner): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$inner.'</Relationships>';
    }

    /** Text for XML: escaped, characters XML 1.0 does not allow removed. */
    public static function x(string $text): string
    {
        $text = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    protected static function theme(): string
    {
        $colours = ['dk1' => '1F2937', 'lt1' => 'FFFFFF', 'dk2' => '172234', 'lt2' => 'EDF2F7', 'accent1' => '1F5FA8', 'accent2' => 'D9770B',
            'accent3' => '0F766E', 'accent4' => '7C3AED', 'accent5' => 'B91C1C', 'accent6' => '6B7280', 'hlink' => '1F5FA8', 'folHlink' => '7C3AED'];
        $scheme = '';

        foreach ($colours as $name => $hex) {
            $scheme .= '<a:'.$name.'><a:srgbClr val="'.$hex.'"/></a:'.$name.'>';
        }

        $fill = '<a:solidFill><a:schemeClr val="phClr"/></a:solidFill>';
        $line = '<a:ln w="9525"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln>';
        $effect = '<a:effectStyle><a:effectLst/></a:effectStyle>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="GWL"><a:themeElements>'
            .'<a:clrScheme name="GWL">'.$scheme.'</a:clrScheme>'
            .'<a:fontScheme name="GWL"><a:majorFont><a:latin typeface="Calibri"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont>'
            .'<a:minorFont><a:latin typeface="Calibri"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont></a:fontScheme>'
            .'<a:fmtScheme name="GWL"><a:fillStyleLst>'.$fill.$fill.$fill.'</a:fillStyleLst>'
            .'<a:lnStyleLst>'.$line.$line.$line.'</a:lnStyleLst>'
            .'<a:effectStyleLst>'.$effect.$effect.$effect.'</a:effectStyleLst>'
            .'<a:bgFillStyleLst>'.$fill.$fill.$fill.'</a:bgFillStyleLst></a:fmtScheme>'
            .'</a:themeElements><a:objectDefaults/><a:extraClrSchemeLst/></a:theme>';
    }
}
