<?php

namespace App\Services\Business;

use DomainException;
use DOMDocument;
use DOMElement;
use DOMXPath;
use ZipArchive;

/**
 * DOCX 安全正文预览：只解析本地内容与白名单格式，不加载外链或执行文档代码。
 */
class DocxReader
{
    private const NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private array $styles = [];

    private array $defaults = [];

    private array $images = [];

    private array $warnings = [];

    /**
     * @return array{html: string, outline: list<array{level: int, text: string}>, excerpt: string, text: string, warnings: list<string>, image_count: int, cover_html: ?string}
     *
     * @throws DomainException 文件缺失或解析失败
     */
    public function read(string $path, array $inlineImages = [], ?string $coverPath = null): array
    {
        $this->warnings = [];
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new DomainException('无法打开 docx 文件');
        }

        try {
            $expanded = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $expanded += $zip->statIndex($i)['size'];
            }
            if ($zip->numFiles > 2000 || $expanded > 64 * 1024 * 1024) {
                throw new DomainException('DOCX 解压后内容过大');
            }
            $xml = $zip->getFromName('word/document.xml');
            $numberingXml = $zip->getFromName('word/numbering.xml');
            $this->loadStyles($zip->getFromName('word/styles.xml'));
            $this->images = [];
            $embedded = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (str_starts_with($name, 'word/media/')) {
                    $embedded[hash('sha256', $zip->getFromIndex($i))] = true;
                }
            }
            $rels = $this->xml($zip->getFromName('word/_rels/document.xml.rels'));
            foreach ($rels?->documentElement?->childNodes ?? [] as $rel) {
                if (! $rel instanceof DOMElement || $rel->getAttribute('TargetMode') === 'External'
                    || ! str_ends_with($rel->getAttribute('Type'), '/image')) {
                    continue;
                }
                $target = $rel->getAttribute('Target');
                if (! preg_match('~^(?:media/|/word/media/)[^/\\\\]+$~', $target)) {
                    continue;
                }
                $data = $zip->getFromName(str_starts_with($target, '/') ? ltrim($target, '/') : 'word/'.$target);
                $this->images[$rel->getAttribute('Id')] = $this->image($data);
            }
        } finally {
            $zip->close();
        }

        if ($xml === false) {
            throw new DomainException('docx 缺少正文（word/document.xml）');
        }

        $dom = $this->xml($xml);
        if (! $dom) {
            throw new DomainException('docx 正文 XML 解析失败');
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', self::NS);
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
        $xpath->registerNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
        $xpath->registerNamespace('v', 'urn:schemas-microsoft-com:vml');
        $xpath->registerNamespace('mc', 'http://schemas.openxmlformats.org/markup-compatibility/2006');
        $this->unwrapContent($xpath);
        foreach (['.//w:object' => '嵌入对象无法完整预览，请将需要的内容转换为正文或图片。',
            './/w:txbxContent' => '文本框无法保持浮动位置，请将内容改为普通正文以保证交付一致。',
            './/wp:anchor' => '浮动图片按正文顺序展示；建议在交付文件中使用嵌入型图片。'] as $query => $warning) {
            if ($xpath->query($query)->length) {
                $this->warnings[] = $warning;
            }
        }

        $numbering = $numberingXml === false ? [] : $this->parseNumbering($numberingXml);

        $body = $xpath->query('/w:document/w:body')->item(0);
        if (! $body instanceof DOMElement) {
            throw new DomainException('docx 正文结构异常（缺少 w:body）');
        }

        $blocks = [];
        $outline = [];
        $plainParts = [];
        $bodyParts = [];
        $lists = [];
        $counters = [];

        $closeList = function (int $depth = 0) use (&$blocks, &$lists): void {
            while (count($lists) > $depth) {
                $blocks[] = '</li></'.array_pop($lists)['tag'].'>';
            }
        };

        foreach ($body->childNodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            if ($node->localName === 'tbl') {
                $closeList();
                $this->readTable($node, $xpath, $numbering, $blocks, $plainParts);

                continue;
            }

            if ($node->localName !== 'p') {
                continue;
            }

            $para = $this->readParagraph($node, $xpath, $numbering);
            if ($para['html'] === '') {
                continue;
            }

            $plainParts[] = $para['text'];
            if (! in_array($para['style'], ['h1', 'h2', 'h3'], true)) {
                $bodyParts[] = $para['text'];
            }

            if ($para['list'] !== null) {
                $tag = $para['list'] === 'disc' ? 'ul' : 'ol';
                $depth = min($para['listLevel'], count($lists), 8);
                if ($lists !== [] && $lists[0]['id'] !== $para['listId']) {
                    $closeList();
                    $depth = 0;
                }
                $closeList($depth + 1);
                if (isset($lists[$depth]) && $lists[$depth]['format'] !== $para['list']) {
                    $closeList($depth);
                }
                $counterKey = $para['listId'].':'.$para['listLevel'];
                $counter = $counters[$counterKey] ?? $para['listStart'];
                if (count($lists) === $depth) {
                    $blocks[] = '<'.$tag.' style="list-style-type:'.$para['list'].'"'.($tag === 'ol' ? ' start="'.$counter.'"' : '').'>';
                    $lists[] = ['tag' => $tag, 'id' => $para['listId'], 'format' => $para['list']];
                } else {
                    $blocks[] = '</li>';
                }
                $blocks[] = '<li style="'.$para['css'].'">'.$para['html'];
                $counters[$counterKey] = $counter + 1;
                foreach (array_keys($counters) as $key) {
                    [$listId, $level] = explode(':', $key);
                    if ($listId === $para['listId'] && (int) $level > $para['listLevel']) {
                        unset($counters[$key]);
                    }
                }

                continue;
            }

            $closeList();

            $tag = $para['style'] === 'quote' ? 'blockquote' : $para['style'];
            $blocks[] = '<'.$tag.' style="'.$para['css'].'">'.$para['html'].'</'.$tag.'>';

            if (in_array($para['style'], ['h1', 'h2', 'h3'], true)) {
                $outline[] = ['level' => (int) $para['style'][1], 'text' => $para['text']];
            }
        }

        $closeList();

        // 与 Worker 一致：独立配图按上传顺序追加文末，已嵌入 DOCX 的同文件不重复。
        foreach ($inlineImages as $imagePath) {
            $data = is_file($imagePath) && is_readable($imagePath) ? file_get_contents($imagePath) : false;
            if ($data === false) {
                $blocks[] = '<p>'.$this->image(false).'</p>';

                continue;
            }
            $digest = hash('sha256', $data);
            if (! isset($embedded[$digest])) {
                $blocks[] = '<p>'.$this->image($data).'</p>';
                $embedded[$digest] = true;
            }
        }

        $text = implode("\n", $plainParts);
        $excerpt = $this->excerpt($bodyParts === [] ? $plainParts : $bodyParts);

        $html = '<div class="docx-preview">'.implode("\n", $blocks).'</div>';
        $cover = $coverPath !== null ? $this->image(is_file($coverPath) && is_readable($coverPath) ? file_get_contents($coverPath) : false) : null;

        return [
            'html' => $html,
            'outline' => $outline,
            'excerpt' => $excerpt,
            'text' => $text,
            'warnings' => array_values(array_unique($this->warnings)),
            'image_count' => substr_count($html, '<img '),
            'cover_html' => $cover,
        ];
    }

    private function unwrapContent(DOMXPath $xpath): void
    {
        foreach (iterator_to_array($xpath->query('//mc:AlternateContent')) as $wrapper) {
            $choice = $xpath->query('./mc:Choice[.//a:blip[@r:embed]]', $wrapper)->item(0)
                ?? $xpath->query('./mc:Fallback', $wrapper)->item(0)
                ?? $xpath->query('./mc:Choice', $wrapper)->item(0);
            if ($choice) {
                while ($choice->firstChild) {
                    $wrapper->parentNode->insertBefore($choice->firstChild, $wrapper);
                }
            }
            $wrapper->parentNode->removeChild($wrapper);
        }
        foreach (array_reverse(iterator_to_array($xpath->query('//w:sdt | //w:smartTag | //w:ins | //w:customXml'))) as $wrapper) {
            $content = $wrapper->localName === 'sdt' ? $xpath->query('./w:sdtContent', $wrapper)->item(0) : $wrapper;
            if ($content) {
                while ($content->firstChild) {
                    $wrapper->parentNode->insertBefore($content->firstChild, $wrapper);
                }
            }
            $wrapper->parentNode->removeChild($wrapper);
        }
    }

    /**
     * 段落：样式（标题/引用）、列表编号、逐 run 的加粗/斜体。
     *
     * @param  array<string, array<int, array{format: string, start: int}>>  $numbering
     * @return array{style: string, list: ?string, listLevel: int, listId: ?string, listStart: int, text: string, html: string, css: string}
     */
    private function readParagraph(DOMElement $p, DOMXPath $xpath, array $numbering): array
    {
        $styleNode = $xpath->query('./w:pPr/w:pStyle/@w:val', $p)->item(0);
        $styleVal = $styleNode?->nodeValue ?? '';
        $inherited = $this->style($styleVal);
        $properties = array_replace($this->defaults, $inherited, $this->properties($xpath->query('./w:pPr', $p)->item(0)));
        $headingStyle = $styleVal;
        for ($depth = 0; $depth < 10 && ! in_array($headingStyle, ['Title', 'Heading1', 'Heading2', 'Heading3', 'Quote', 'IntenseQuote'], true); $depth++) {
            $headingStyle = $this->styles[$headingStyle]['basedOn'] ?? '';
        }
        $style = match ($headingStyle) {
            'Title', 'Heading1' => 'h1',
            'Heading2' => 'h2',
            'Heading3' => 'h3',
            'Quote', 'IntenseQuote' => 'quote',
            default => 'p',
        };

        $list = null;
        $numId = $properties['numPr.numId'] ?? null;
        $ilvl = max(0, min(8, (int) ($properties['numPr.ilvl'] ?? 0)));
        $listStart = 1;
        if ($numId !== null && $numId !== '0') {
            $list = $numbering[$numId][$ilvl]['format'] ?? 'disc';
            $listStart = $numbering[$numId][$ilvl]['start'] ?? 1;
        }

        $htmlParts = [];
        $textParts = [];
        /** @var DOMElement $run */
        foreach ($xpath->query('./w:r | ./w:hyperlink/w:r', $p) as $run) {
            $text = '';
            $content = '';
            foreach ($run->childNodes as $part) {
                if (! $part instanceof DOMElement) {
                    continue;
                }
                if (in_array($part->localName, ['t', 'tab', 'br', 'cr'], true)) {
                    $value = match ($part->localName) {
                        't' => $part->textContent,
                        'tab' => '    ',
                        default => "\n",
                    };
                    $text .= $value;
                    $content .= str_replace("\n", '<br>', htmlspecialchars($value, ENT_QUOTES, 'UTF-8'));
                } elseif (in_array($part->localName, ['drawing', 'pict'], true)) {
                    $width = $xpath->query('.//wp:extent/@cx', $part)->item(0)?->nodeValue;
                    $references = $xpath->query('.//a:blip/@r:embed | .//v:imagedata/@r:id', $part);
                    if (! $references->length) {
                        $content .= $this->missingImage();
                    }
                    foreach ($references as $rid) {
                        $image = $this->images[$rid->nodeValue] ?? $this->missingImage();
                        if (is_numeric($width) && $width > 0) {
                            $image = preg_replace('/width="\d+"/', 'width="'.max(1, min(4000, round($width / 9525))).'"', $image);
                        }
                        $content .= $image;
                    }
                }
            }
            $textParts[] = $text;
            $runStyle = $xpath->query('./w:rPr/w:rStyle/@w:val', $run)->item(0)?->nodeValue ?? '';
            $css = $this->css(array_replace($properties, $this->style($runStyle), $this->properties($xpath->query('./w:rPr', $run)->item(0))), false);
            $htmlParts[] = $css === '' ? $content : '<span style="'.$css.'">'.$content.'</span>';
        }

        return [
            'style' => $style,
            'list' => $list,
            'listLevel' => $ilvl,
            'listId' => $numId,
            'listStart' => $listStart,
            'text' => trim(implode('', $textParts)),
            'html' => $htmlParts === [] ? '<br>' : implode('', $htmlParts),
            'css' => $this->css($properties, true).$this->borders($xpath->query('./w:pPr/w:pBdr', $p)->item(0)),
        ];
    }

    /**
     * 保留表格各单元格的段落、文字格式、配图及横向合并。
     *
     * @param  list<string>  $blocks
     * @param  list<string>  $plainParts
     */
    private function readTable(DOMElement $tbl, DOMXPath $xpath, array $numbering, array &$blocks, array &$plainParts): void
    {
        $rows = [];
        $merged = [];
        $tableCss = $this->borders($xpath->query('./w:tblPr/w:tblBorders', $tbl)->item(0));
        foreach ($xpath->query('./w:tr', $tbl) as $tr) {
            $cells = [];
            $column = 0;
            foreach ($xpath->query('./w:tc', $tr) as $tc) {
                $span = max(1, min(100, (int) ($xpath->query('./w:tcPr/w:gridSpan/@w:val', $tc)->item(0)?->nodeValue ?? 1)));
                $vertical = $xpath->query('./w:tcPr/w:vMerge', $tc)->item(0);
                if ($vertical && $vertical->getAttribute('w:val') !== 'restart' && isset($merged[$column])) {
                    [$rowIndex, $cellIndex] = $merged[$column];
                    $rows[$rowIndex][$cellIndex]['rowspan']++;
                    $column += $span;

                    continue;
                }
                $paragraphs = [];
                foreach ($tc->childNodes as $child) {
                    if (! $child instanceof DOMElement) {
                        continue;
                    }
                    if ($child->localName === 'p') {
                        $para = $this->readParagraph($child, $xpath, $numbering);
                        if ($para['list'] !== null) {
                            $this->warnings[] = '表格内列表暂按普通段落展示；需要保留编号和层级时请将列表移到表格外。';
                        }
                        $plainParts[] = $para['text'];
                        $paragraphs[] = '<p style="'.$para['css'].'">'.$para['html'].'</p>';
                    } elseif ($child->localName === 'tbl') {
                        $this->readTable($child, $xpath, $numbering, $paragraphs, $plainParts);
                    }
                }
                $cellProps = $this->properties($xpath->query('./w:tcPr', $tc)->item(0));
                $css = $this->css($cellProps, true).$tableCss.$this->borders($xpath->query('./w:tcPr/w:tcBorders', $tc)->item(0));
                if ($align = ['top' => 'top', 'center' => 'middle', 'bottom' => 'bottom'][$cellProps['vAlign'] ?? ''] ?? null) {
                    $css .= ';vertical-align:'.$align;
                }
                if ($vertical?->getAttribute('w:val') === 'restart') {
                    $merged[$column] = [count($rows), count($cells)];
                } else {
                    unset($merged[$column]);
                }
                $cells[] = ['colspan' => $span, 'rowspan' => 1, 'css' => $css, 'html' => implode('', $paragraphs)];
                $column += $span;
            }
            $rows[] = $cells;
        }

        if ($rows === []) {
            return;
        }

        $html = ['<table>'];
        foreach ($rows as $row) {
            $html[] = '<tr>';
            foreach ($row as $cell) {
                $html[] = '<td colspan="'.$cell['colspan'].'" rowspan="'.$cell['rowspan'].'" style="'.$cell['css'].'">'.$cell['html'].'</td>';
            }
            $html[] = '</tr>';
        }
        $html[] = '</table>';
        $blocks[] = implode('', $html);
    }

    private function borders(?\DOMNode $node): string
    {
        $css = '';
        foreach ($node?->childNodes ?? [] as $side) {
            if (! $side instanceof DOMElement || ! in_array($side->localName, ['top', 'right', 'bottom', 'left'], true)) {
                continue;
            }
            $kind = $side->getAttribute('w:val');
            if (in_array($kind, ['nil', 'none'], true)) {
                $css .= ';border-'.$side->localName.':none';

                continue;
            }
            $style = ['dotted' => 'dotted', 'dashed' => 'dashed', 'double' => 'double'][$kind] ?? 'solid';
            $color = $side->getAttribute('w:color');
            $color = preg_match('/^[a-f0-9]{6}$/i', $color) ? '#'.$color : '#ddd';
            $size = $side->getAttribute('w:sz');
            $width = is_numeric($size) ? max(0.5, min(12, $size / 8)) : 1;
            $css .= ';border-'.$side->localName.':'.$width.'pt '.$style.' '.$color;
        }

        return $css;
    }

    private function xml(string|false $xml): ?DOMDocument
    {
        if ($xml === false || trim($xml) === '' || strlen($xml) > 8 * 1024 * 1024 || preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new DOMDocument;

            return $dom->loadXML($xml, LIBXML_NONET) ? $dom : null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function image(string|false $data): string
    {
        $size = $data !== false && strlen($data) <= 15 * 1024 * 1024 ? @getimagesizefromstring($data) : false;
        if (! $size || $size[0] * $size[1] > 40000000 || ! in_array($size['mime'], ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            return $this->missingImage();
        }

        return '<img alt="正文配图" width="'.$size[0].'" src="data:'.$size['mime'].';base64,'.base64_encode($data).'">';
    }

    private function missingImage(): string
    {
        $this->warnings[] = '部分图片缺失、格式不支持或使用了外链，请将图片嵌入 DOCX 后重新交付。';

        return '<span class="preview-missing">【图片无法预览】</span>';
    }

    private function loadStyles(string|false $xml): void
    {
        $this->styles = [];
        $this->defaults = [];
        $dom = $this->xml($xml);
        if (! $dom) {
            return;
        }
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', self::NS);
        foreach ($xpath->query('/w:styles/w:docDefaults/w:rPrDefault/w:rPr | /w:styles/w:docDefaults/w:pPrDefault/w:pPr') as $node) {
            $this->defaults = array_replace($this->defaults, $this->properties($node));
        }
        $defaultStyle = '';
        foreach ($xpath->query('/w:styles/w:style') as $node) {
            $properties = [];
            foreach ($xpath->query('./w:pPr | ./w:rPr', $node) as $props) {
                $properties = array_replace($properties, $this->properties($props));
            }
            $id = $node->getAttribute('w:styleId');
            $this->styles[$id] = ['properties' => $properties, 'basedOn' => $xpath->query('./w:basedOn/@w:val', $node)->item(0)?->nodeValue ?? ''];
            if ($node->getAttribute('w:default') === '1' && $node->getAttribute('w:type') === 'paragraph') {
                $defaultStyle = $id;
            }
        }
        $this->defaults = array_replace($this->defaults, $this->style($defaultStyle));
    }

    private function style(string $id, int $depth = 0): array
    {
        if ($depth >= 10 || ! isset($this->styles[$id])) {
            return [];
        }
        $style = $this->styles[$id];

        return array_replace($this->style($style['basedOn'], $depth + 1), $style['properties']);
    }

    private function properties(?\DOMNode $node): array
    {
        $properties = [];
        foreach ($node?->childNodes ?? [] as $property) {
            if (! $property instanceof DOMElement || $property->namespaceURI !== self::NS) {
                continue;
            }
            $properties[$property->localName] = $property->hasAttribute('w:val') ? $property->getAttribute('w:val') : '1';
            foreach ($property->attributes as $attribute) {
                $properties[$property->localName.'.'.$attribute->localName] = $attribute->value;
            }
            if ($property->localName === 'numPr') {
                foreach ($property->childNodes as $numbering) {
                    if ($numbering instanceof DOMElement && in_array($numbering->localName, ['numId', 'ilvl'], true)) {
                        $properties['numPr.'.$numbering->localName] = $numbering->getAttribute('w:val');
                    }
                }
            }
        }

        return $properties;
    }

    private function css(array $properties, bool $paragraph): string
    {
        $css = [];
        foreach (['b' => ['font-weight', 'bold', 'normal'], 'i' => ['font-style', 'italic', 'normal'], 'u' => ['text-decoration', 'underline', 'none']] as $key => [$property, $on, $off]) {
            if (! $paragraph && isset($properties[$key])) {
                $css[] = $property.':'.(in_array($properties[$key], ['0', 'false', 'off', 'none'], true) ? $off : $on);
            }
        }
        if (! $paragraph && isset($properties['strike']) && ! in_array($properties['strike'], ['0', 'false', 'off'], true)) {
            $css[] = 'text-decoration:line-through';
        }
        if (! $paragraph && in_array($properties['vertAlign'] ?? '', ['superscript', 'subscript'], true)) {
            $css[] = 'vertical-align:'.($properties['vertAlign'] === 'superscript' ? 'super' : 'sub');
            $css[] = 'font-size:smaller';
        }
        foreach (['color' => 'color', 'shd.fill' => 'background-color'] as $key => $property) {
            if (preg_match('/^[a-f0-9]{6}$/i', $properties[$key] ?? '')) {
                $css[] = $property.':#'.$properties[$key];
            }
        }
        if (! $paragraph && is_numeric($properties['sz'] ?? null)) {
            $css[] = 'font-size:'.max(6, min(72, $properties['sz'] / 2)).'pt';
        }
        if (! $paragraph && preg_match('/^[\p{L}\p{N} ,_-]{1,80}$/u', $font = $properties['rFonts.eastAsia'] ?? $properties['rFonts.ascii'] ?? '')) {
            $css[] = 'font-family:'.htmlspecialchars($font, ENT_QUOTES, 'UTF-8');
        }
        if ($paragraph) {
            $alignment = ['left' => 'left', 'right' => 'right', 'center' => 'center', 'both' => 'justify', 'distribute' => 'justify'][$properties['jc'] ?? ''] ?? null;
            if ($alignment) {
                $css[] = 'text-align:'.$alignment;
            }
            foreach (['spacing.before' => 'margin-top', 'spacing.after' => 'margin-bottom', 'ind.left' => 'margin-left', 'ind.right' => 'margin-right', 'ind.firstLine' => 'text-indent'] as $key => $property) {
                if (is_numeric($properties[$key] ?? null)) {
                    $css[] = $property.':'.max(0, min(144, $properties[$key] / 20)).'pt';
                }
            }
            if (is_numeric($properties['spacing.line'] ?? null)) {
                $line = $properties['spacing.line'];
                $css[] = 'line-height:'.(($properties['spacing.lineRule'] ?? 'auto') === 'auto' ? max(1, min(4, $line / 240)) : max(6, min(144, $line / 20)).'pt');
            }
        }

        return implode(';', $css);
    }

    /**
     * @param  array<string, array<int, string>>  $numbering
     */
    private function parseNumbering(string $xml): array
    {
        $dom = $this->xml($xml);
        if (! $dom) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', self::NS);

        $abstracts = [];
        foreach ($xpath->query('/w:numbering/w:abstractNum') as $abs) {
            /** @var DOMElement $abs */
            $id = $abs->getAttribute('w:abstractNumId');
            foreach ($xpath->query('./w:lvl', $abs) as $lvl) {
                /** @var DOMElement $lvl */
                $ilvl = (int) $lvl->getAttribute('w:ilvl');
                $fmt = $xpath->query('./w:numFmt/@w:val', $lvl)->item(0)?->nodeValue ?? 'bullet';
                $abstracts[$id][$ilvl] = [
                    'format' => ['bullet' => 'disc', 'lowerLetter' => 'lower-alpha', 'upperLetter' => 'upper-alpha',
                        'lowerRoman' => 'lower-roman', 'upperRoman' => 'upper-roman'][$fmt] ?? 'decimal',
                    'start' => max(1, (int) ($xpath->query('./w:start/@w:val', $lvl)->item(0)?->nodeValue ?? 1)),
                ];
            }
        }

        $numbering = [];
        foreach ($xpath->query('/w:numbering/w:num') as $num) {
            /** @var DOMElement $num */
            $numId = $num->getAttribute('w:numId');
            $absId = $xpath->query('./w:abstractNumId/@w:val', $num)->item(0)?->nodeValue;
            if ($absId !== null && isset($abstracts[$absId])) {
                $numbering[$numId] = $abstracts[$absId];
                foreach ($xpath->query('./w:lvlOverride', $num) as $override) {
                    $level = (int) $override->getAttribute('w:ilvl');
                    if (isset($numbering[$numId][$level])) {
                        $start = $xpath->query('./w:startOverride/@w:val', $override)->item(0)?->nodeValue;
                        if ($start !== null) {
                            $numbering[$numId][$level]['start'] = max(1, (int) $start);
                        }
                    }
                }
            }
        }

        return $numbering;
    }

    /**
     * 摘要：取正文段落（跳过标题）前 400 字；无正文时退回标题拼接。
     *
     * @param  list<string>  $plainParts
     */
    private function excerpt(array $plainParts): string
    {
        $text = trim(implode('', $plainParts));
        if (mb_strlen($text) > 400) {
            $text = mb_substr($text, 0, 400).'…';
        }

        return $text;
    }
}
