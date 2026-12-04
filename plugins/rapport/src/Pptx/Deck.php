<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport\Pptx;

use RuntimeException;
use ZipArchive;

/**
 * Présentation construite sur un modèle .pptx.
 *
 * Le modèle apporte la charte : thème (couleurs, polices), masque, dispositions,
 * logo. Ses diapositives d'exemple, notes et graphiques sont retirés ; les
 * diapositives produites par Slide les remplacent. Écriture avec ZipArchive (OOXML).
 */
final class Deck
{
    private const REL     = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
    private const CT_PML  = 'application/vnd.openxmlformats-officedocument.presentationml.';
    private const CT_CHART = 'application/vnd.openxmlformats-officedocument.drawingml.chart+xml';

    /** @var array<string, string> parties du modèle, intactes (chemin => contenu) */
    private array $template = [];

    /** @var array<string, string> parties de la présentation produite */
    private array $parts = [];

    /** @var list<Slide> */
    private array $slides = [];

    private int $charts = 0;

    public function __construct(string $template)
    {
        $zip = new ZipArchive();
        if (!is_readable($template) || $zip->open($template, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Modèle de présentation illisible : ' . basename($template));
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (!str_ends_with($name, '/')) {
                $this->template[$name] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();

        foreach (['[Content_Types].xml', 'ppt/presentation.xml', 'ppt/_rels/presentation.xml.rels'] as $required) {
            if (!isset($this->template[$required])) {
                throw new RuntimeException('Modèle de présentation incomplet : ' . $required);
            }
        }

        // Retire le contenu d'exemple du modèle.
        foreach ($this->template as $name => $content) {
            if (!preg_match('#^ppt/(slides|notesSlides|charts|embeddings)/#', $name)) {
                $this->parts[$name] = $content;
            }
        }
        $this->parts['[Content_Types].xml'] = (string) preg_replace(
            '#<Override PartName="/ppt/(?:slides|notesSlides|charts|embeddings)/[^"]*"[^>]*/>#',
            '',
            $this->parts['[Content_Types].xml']
        );
        $this->parts['ppt/_rels/presentation.xml.rels'] = (string) preg_replace(
            '#<Relationship [^>]*Type="' . preg_quote(self::REL, '#') . 'slide"[^>]*/>#',
            '',
            $this->parts['ppt/_rels/presentation.xml.rels']
        );
    }

    /** Partie du modèle d'origine (ex. relations d'une diapositive d'exemple). */
    public function templatePart(string $name): ?string
    {
        return $this->template[$name] ?? null;
    }

    /**
     * Image utilisée par une diapositive d'exemple du modèle, copiée dans la
     * présentation (ex. logo de la couverture, pictogramme). Null si absente.
     *
     * @return ?string chemin de la partie, ex. « ppt/media/image-1-1.png »
     */
    public function templateImage(int $slide, int $index = 0): ?string
    {
        $rels = $this->template['ppt/slides/_rels/slide' . $slide . '.xml.rels'] ?? '';
        preg_match_all('#Type="' . preg_quote(self::REL, '#') . 'image"[^>]*Target="([^"]+)"|Target="([^"]+)"[^>]*Type="' . preg_quote(self::REL, '#') . 'image"#', $rels, $m, PREG_SET_ORDER);
        if (!isset($m[$index])) {
            return null;
        }
        $part = self::resolve('ppt/slides/', $m[$index][1] ?: $m[$index][2]);
        if (!isset($this->template[$part])) {
            return null;
        }
        $this->parts[$part] = $this->template[$part];
        return $part;
    }

    /** Remplace un texte dans une partie conservée (ex. pied de page d'une disposition). */
    public function replaceText(string $part, string $search, string $replace): bool
    {
        if (!isset($this->parts[$part]) || !str_contains($this->parts[$part], $search)) {
            return false;
        }
        $this->parts[$part] = str_replace($search, $replace, $this->parts[$part]);
        return true;
    }

    /** Remplace par expression régulière dans une partie conservée. */
    public function replaceRegex(string $part, string $pattern, string $replace): bool
    {
        if (!isset($this->parts[$part])) {
            return false;
        }
        $result = preg_replace($pattern, $replace, $this->parts[$part], 1, $count);
        if ($result === null || $count === 0) {
            return false;
        }
        $this->parts[$part] = $result;
        return true;
    }

    /**
     * Ajoute un graphique (XML de Chart) et son classeur.
     *
     * @param array{xml: string, workbook: ?string} $chart
     * @return string chemin de la partie, à passer à Slide::chart()
     */
    public function addChart(array $chart): string
    {
        $n    = ++$this->charts;
        $part = 'ppt/charts/chart' . $n . '.xml';
        $xml  = $chart['xml'];
        if ($chart['workbook'] !== null) {
            $book                = 'ppt/embeddings/Microsoft_Excel_Worksheet' . $n . '.xlsx';
            $this->parts[$book]  = $chart['workbook'];
            $this->parts['ppt/charts/_rels/chart' . $n . '.xml.rels'] = self::rels([
                'rId1' => ['type' => 'package', 'target' => '../embeddings/Microsoft_Excel_Worksheet' . $n . '.xlsx'],
            ]);
            $this->defaultType('xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        } else {
            $xml = (string) preg_replace('#<c:externalData .*?</c:externalData>#', '', $xml);
        }
        $this->parts[$part] = $xml;
        $this->override('/' . $part, self::CT_CHART);
        return $part;
    }

    public function addSlide(Slide $slide): void
    {
        $this->slides[] = $slide;
    }

    public function count(): int
    {
        return count($this->slides);
    }

    /** Écrit le fichier .pptx. */
    public function save(string $file, string $title, string $company): void
    {
        $parts = $this->parts;
        $ids   = '';
        $rels  = '';
        $types = '';
        foreach ($this->slides as $i => $slide) {
            $n     = $i + 1;
            $links = [];
            foreach ($slide->relations() as $rid => $rel) {
                $links[$rid] = ['type' => $rel['type'], 'target' => '../' . substr($rel['target'], strlen('ppt/'))];
            }
            $links['rIdLayout'] = ['type' => 'slideLayout', 'target' => '../slideLayouts/' . $slide->layout];
            if ($slide->getNotes() !== '') {
                $links['rIdNotes'] = ['type' => 'notesSlide', 'target' => '../notesSlides/notesSlide' . $n . '.xml'];
                $parts['ppt/notesSlides/notesSlide' . $n . '.xml'] = self::notesXml($slide->getNotes(), $n);
                $parts['ppt/notesSlides/_rels/notesSlide' . $n . '.xml.rels'] = self::rels([
                    'rId1' => ['type' => 'notesMaster', 'target' => '../notesMasters/notesMaster1.xml'],
                    'rId2' => ['type' => 'slide', 'target' => '../slides/slide' . $n . '.xml'],
                ]);
                $types .= '<Override PartName="/ppt/notesSlides/notesSlide' . $n . '.xml" ContentType="' . self::CT_PML . 'notesSlide+xml"/>';
            }
            $parts['ppt/slides/slide' . $n . '.xml']             = $slide->xml();
            $parts['ppt/slides/_rels/slide' . $n . '.xml.rels'] = self::rels($links);
            $types .= '<Override PartName="/ppt/slides/slide' . $n . '.xml" ContentType="' . self::CT_PML . 'slide+xml"/>';
            $ids   .= '<p:sldId id="' . (256 + $i) . '" r:id="rIdSlide' . $n . '"/>';
            $rels  .= '<Relationship Id="rIdSlide' . $n . '" Type="' . self::REL . 'slide" Target="slides/slide' . $n . '.xml"/>';
        }

        $parts['ppt/presentation.xml'] = (string) preg_replace(
            '#<p:sldIdLst>.*?</p:sldIdLst>|<p:sldIdLst/>#s',
            '<p:sldIdLst>' . $ids . '</p:sldIdLst>',
            $parts['ppt/presentation.xml']
        );
        $parts['ppt/_rels/presentation.xml.rels'] = str_replace('</Relationships>', $rels . '</Relationships>', $parts['ppt/_rels/presentation.xml.rels']);
        $parts['[Content_Types].xml']             = str_replace('</Types>', $types . '</Types>', $parts['[Content_Types].xml']);
        $parts['docProps/app.xml']                = self::appXml(count($this->slides), $company);
        $parts['docProps/core.xml']               = self::coreXml($title, $company);

        // Images du modèle qui ne servent plus (celles des diapositives d'exemple).
        $used = [];
        foreach ($parts as $name => $content) {
            if (preg_match('#^(.*/)?_rels/([^/]+)\.rels$#', $name, $m)) {
                $base = ($m[1] ?? '');
                preg_match_all('#Target="([^"]+)"#', $content, $targets);
                foreach ($targets[1] as $target) {
                    $used[self::resolve($base, $target)] = true;
                }
            }
        }
        foreach (array_keys($parts) as $name) {
            if (str_starts_with($name, 'ppt/media/') && !isset($used[$name])) {
                unset($parts[$name]);
            }
        }
        // Types déclarés pour des parties absentes (le modèle pptxgenjs en déclare 11 masques pour 1).
        $parts['[Content_Types].xml'] = (string) preg_replace_callback(
            '#<Override PartName="/([^"]+)"[^>]*/>#',
            static fn($m) => isset($parts[$m[1]]) ? $m[0] : '',
            $parts['[Content_Types].xml']
        );

        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Écriture de la présentation impossible.');
        }
        // [Content_Types].xml en premier, comme PowerPoint.
        $zip->addFromString('[Content_Types].xml', $parts['[Content_Types].xml']);
        unset($parts['[Content_Types].xml']);
        foreach ($parts as $name => $content) {
            $zip->addFromString($name, $content);
        }
        if (!$zip->close()) {
            throw new RuntimeException('Écriture de la présentation impossible.');
        }
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    /** Chemin d'une cible de relation, depuis le dossier de la partie source. */
    private static function resolve(string $base, string $target): string
    {
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }
        $stack = $base === '' ? [] : explode('/', trim($base, '/'));
        foreach (explode('/', $target) as $segment) {
            if ($segment === '..') {
                array_pop($stack);
            } elseif ($segment !== '.' && $segment !== '') {
                $stack[] = $segment;
            }
        }
        return implode('/', $stack);
    }

    /** @param array<string, array{type: string, target: string}> $rels */
    private static function rels(array $rels): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($rels as $rid => $rel) {
            $type = str_contains($rel['type'], '/') ? $rel['type'] : self::REL . $rel['type'];
            $xml .= '<Relationship Id="' . $rid . '" Type="' . $type . '" Target="' . Slide::esc($rel['target']) . '"/>';
        }
        return $xml . '</Relationships>';
    }

    private function override(string $part, string $type): void
    {
        $this->parts['[Content_Types].xml'] = str_replace('</Types>', '<Override PartName="' . $part . '" ContentType="' . $type . '"/></Types>', $this->parts['[Content_Types].xml']);
    }

    private function defaultType(string $extension, string $type): void
    {
        if (!str_contains($this->parts['[Content_Types].xml'], 'Extension="' . $extension . '"')) {
            $this->parts['[Content_Types].xml'] = (string) preg_replace('#(<Types[^>]*>)#', '$1<Default Extension="' . $extension . '" ContentType="' . $type . '"/>', $this->parts['[Content_Types].xml'], 1);
        }
    }

    private static function notesXml(string $notes, int $number): string
    {
        $paragraphs = '';
        foreach (explode("\n", $notes) as $line) {
            $paragraphs .= '<a:p><a:r><a:rPr lang="fr-FR" dirty="0"/><a:t>' . Slide::esc($line) . '</a:t></a:r></a:p>';
        }
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<p:notes xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            . '<p:cSld><p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            . '<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            . '<p:sp><p:nvSpPr><p:cNvPr id="2" name="Image de la diapositive"/><p:cNvSpPr><a:spLocks noGrp="1" noRot="1" noChangeAspect="1"/></p:cNvSpPr><p:nvPr><p:ph type="sldImg"/></p:nvPr></p:nvSpPr><p:spPr/></p:sp>'
            . '<p:sp><p:nvSpPr><p:cNvPr id="3" name="Notes"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="body" idx="1"/></p:nvPr></p:nvSpPr><p:spPr/>'
            . '<p:txBody><a:bodyPr/><a:lstStyle/>' . $paragraphs . '</p:txBody></p:sp>'
            . '<p:sp><p:nvSpPr><p:cNvPr id="4" name="Numéro de diapositive"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="sldNum" sz="quarter" idx="10"/></p:nvPr></p:nvSpPr><p:spPr/>'
            . '<p:txBody><a:bodyPr/><a:lstStyle/><a:p><a:fld id="{F7021451-1387-4CA6-816F-3879F97B5CBC}" type="slidenum"><a:rPr lang="fr-FR"/><a:t>' . $number . '</a:t></a:fld><a:endParaRPr lang="fr-FR"/></a:p></p:txBody></p:sp>'
            . '</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:notes>';
    }

    private static function appXml(int $slides, string $company): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<TotalTime>0</TotalTime><Application>Microsoft Office PowerPoint</Application><PresentationFormat>Widescreen</PresentationFormat>'
            . '<Slides>' . $slides . '</Slides><Notes>' . $slides . '</Notes><HiddenSlides>0</HiddenSlides>'
            . '<Company>' . Slide::esc($company) . '</Company><LinksUpToDate>false</LinksUpToDate><SharedDoc>false</SharedDoc>'
            . '<HyperlinksChanged>false</HyperlinksChanged><AppVersion>16.0000</AppVersion></Properties>';
    }

    private static function coreXml(string $title, string $company): string
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . Slide::esc($title) . '</dc:title><dc:creator>' . Slide::esc($company) . '</dc:creator><cp:lastModifiedBy>' . Slide::esc($company) . '</cp:lastModifiedBy>'
            . '<cp:revision>1</cp:revision><dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>';
    }
}
