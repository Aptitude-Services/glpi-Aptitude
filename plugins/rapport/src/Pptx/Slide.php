<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport\Pptx;

/**
 * Diapositive en construction : formes DrawingML positionnées en pouces.
 *
 * Couleurs : « accent1 », « tx1 »… (couleurs du thème du modèle) ou code hexadécimal
 * « E6E2DC ». Polices : Montserrat pour le gras, Montserrat Light sinon, comme le modèle.
 */
final class Slide
{
    public const EMU        = 914400;
    public const FONT_BOLD  = 'Montserrat';
    public const FONT_LIGHT = 'Montserrat Light';

    private const NS_C = 'http://schemas.openxmlformats.org/drawingml/2006/chart';

    /** Largeur moyenne d'un caractère en em (estimation pour l'ajustement du texte). */
    private const CHAR_EM_LIGHT = 0.58;
    private const CHAR_EM_BOLD  = 0.62;
    private const LINE_HEIGHT   = 1.2;

    /** Retrait des listes à puces (pouces). */
    public const BULLET_INDENT = 0.375;

    /** @var list<string> */
    private array $shapes = [];
    private int $nextId = 2;

    /** @var array<string, array{type: string, target: string}> rId => relation */
    private array $rels = [];

    private string $notes = '';

    /**
     * @param string $layout fichier de la disposition, ex. « slideLayout2.xml »
     * @param string $name   nom interne de la diapositive
     */
    public function __construct(public readonly string $layout, public readonly string $name = '')
    {
    }

    // ------------------------------------------------------------------
    // Formes
    // ------------------------------------------------------------------

    /**
     * Forme géométrique sans texte.
     *
     * @param array{geom?: string, radius?: float, fill?: ?string, line?: ?string, lineW?: float, name?: string} $o
     *        radius : rayon des coins d'un roundRect en pouces (0,08 par défaut, comme le modèle)
     */
    public function shape(float $x, float $y, float $w, float $h, array $o = []): void
    {
        $geom = $o['geom'] ?? 'rect';
        $adj  = '';
        if ($geom === 'roundRect') {
            $radius = $o['radius'] ?? 0.08;
            $adj    = '<a:gd name="adj" fmla="val ' . min(50000, (int) round($radius / max(0.01, min($w, $h)) * 100000)) . '"/>';
        }
        $fill = array_key_exists('fill', $o) && $o['fill'] === null ? '<a:noFill/>' : '<a:solidFill>' . self::color($o['fill'] ?? 'bg1') . '</a:solidFill>';
        $line = $o['line'] ?? null;
        $ln   = $line === null
            ? '<a:ln><a:noFill/></a:ln>'
            : '<a:ln w="' . (int) round(($o['lineW'] ?? 1.0) * 12700) . '"><a:solidFill>' . self::color($line) . '</a:solidFill><a:prstDash val="solid"/></a:ln>';

        $id             = $this->nextId++;
        $this->shapes[] = '<p:sp><p:nvSpPr><p:cNvPr id="' . $id . '" name="' . self::esc($o['name'] ?? ('Forme ' . $id)) . '"/><p:cNvSpPr/><p:nvPr/></p:nvSpPr>'
            . '<p:spPr>' . self::xfrm($x, $y, $w, $h) . '<a:prstGeom prst="' . $geom . '"><a:avLst>' . $adj . '</a:avLst></a:prstGeom>' . $fill . $ln . '</p:spPr></p:sp>';
    }

    /**
     * Zone de texte sans marges intérieures.
     *
     * @param string|list<string|array{text: string, bold?: bool, color?: string, size?: float}> $content
     *        une chaîne (un paragraphe ; « \n » = saut de ligne) ou une liste de paragraphes
     * @param array{size?: float, bold?: bool, color?: string, align?: string, anchor?: string,
     *              bullet?: bool, after?: float, spc?: int, name?: string} $o
     *        size en points ; align l|ctr|r ; anchor t|ctr|b ; after = espace après chaque paragraphe (pt)
     */
    public function text(float $x, float $y, float $w, float $h, string|array $content, array $o = []): void
    {
        $paragraphs = is_array($content) ? $content : [$content];
        $xml        = '';
        foreach ($paragraphs as $paragraph) {
            $run   = is_array($paragraph) ? $paragraph : ['text' => $paragraph];
            $style = $run + $o;
            $xml  .= self::paragraph((string) $run['text'], $style);
        }
        if ($xml === '') {
            $xml = '<a:p><a:endParaRPr lang="fr-FR"/></a:p>';
        }

        $id             = $this->nextId++;
        $this->shapes[] = '<p:sp><p:nvSpPr><p:cNvPr id="' . $id . '" name="' . self::esc($o['name'] ?? ('Texte ' . $id)) . '"/><p:cNvSpPr txBox="1"/><p:nvPr/></p:nvSpPr>'
            . '<p:spPr>' . self::xfrm($x, $y, $w, $h) . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom><a:noFill/><a:ln><a:noFill/></a:ln></p:spPr>'
            . '<p:txBody><a:bodyPr wrap="square" lIns="0" tIns="0" rIns="0" bIns="0" rtlCol="0" anchor="' . ($o['anchor'] ?? 't') . '"><a:noAutofit/></a:bodyPr><a:lstStyle/>'
            . $xml . '</p:txBody></p:sp>';
    }

    /** Image du paquet (chemin depuis la racine, ex. « ppt/media/logo.png »). */
    public function picture(string $part, float $x, float $y, float $w, float $h, string $descr = ''): void
    {
        $rid            = $this->relate('image', $part);
        $id             = $this->nextId++;
        $this->shapes[] = '<p:pic><p:nvPicPr><p:cNvPr id="' . $id . '" name="Image ' . $id . '" descr="' . self::esc($descr) . '"/>'
            . '<p:cNvPicPr><a:picLocks noChangeAspect="1"/></p:cNvPicPr><p:nvPr/></p:nvPicPr>'
            . '<p:blipFill><a:blip r:embed="' . $rid . '"/><a:stretch><a:fillRect/></a:stretch></p:blipFill>'
            . '<p:spPr>' . self::xfrm($x, $y, $w, $h) . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr></p:pic>';
    }

    /** Cadre d'un graphique du paquet (ex. « ppt/charts/chart1.xml »). */
    public function chart(string $part, float $x, float $y, float $w, float $h, string $name = ''): void
    {
        $rid            = $this->relate('chart', $part);
        $id             = $this->nextId++;
        $this->shapes[] = '<p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="' . $id . '" name="' . self::esc($name ?: 'Graphique ' . $id) . '"/><p:cNvGraphicFramePr/><p:nvPr/></p:nvGraphicFramePr>'
            . '<p:xfrm><a:off x="' . self::emu($x) . '" y="' . self::emu($y) . '"/><a:ext cx="' . self::emu($w) . '" cy="' . self::emu($h) . '"/></p:xfrm>'
            . '<a:graphic><a:graphicData uri="' . self::NS_C . '"><c:chart xmlns:c="' . self::NS_C . '" r:id="' . $rid . '"/></a:graphicData></a:graphic></p:graphicFrame>';
    }

    /**
     * Tableau : en-tête sur fond pêche, filets fins, comme le modèle.
     *
     * @param list<float>                                   $widths largeurs des colonnes (pouces)
     * @param list<list<string|array{text: string, bold?: bool, color?: string}>> $rows première ligne = en-tête
     */
    public function table(float $x, float $y, array $widths, array $rows, float $rowH, float $size = 12, string $name = 'Tableau'): void
    {
        $border = static fn(string $side) => '<a:' . $side . ' w="6350" cap="flat" cmpd="sng" algn="ctr"><a:solidFill><a:srgbClr val="E6E2DC"/></a:solidFill><a:prstDash val="solid"/><a:round/></a:' . $side . '>';
        $lines  = $border('lnL') . $border('lnR') . $border('lnT') . $border('lnB');

        $xml = '<a:tbl><a:tblPr firstRow="1"/><a:tblGrid>';
        foreach ($widths as $width) {
            $xml .= '<a:gridCol w="' . self::emu($width) . '"/>';
        }
        $xml .= '</a:tblGrid>';
        foreach ($rows as $r => $row) {
            $xml .= '<a:tr h="' . self::emu($rowH) . '">';
            foreach ($row as $cell) {
                $cell  = is_array($cell) ? $cell : ['text' => $cell];
                $style = $cell + ['size' => $size, 'bold' => $r === 0, 'color' => '111111'];
                $xml  .= '<a:tc><a:txBody><a:bodyPr/><a:lstStyle/>' . self::paragraph((string) $cell['text'], $style) . '</a:txBody>'
                    . '<a:tcPr marL="91440" marR="91440" marT="36576" marB="36576" anchor="ctr">' . $lines
                    . ($r === 0 ? '<a:solidFill><a:srgbClr val="FDEEE0"/></a:solidFill>' : '<a:noFill/>') . '</a:tcPr></a:tc>';
            }
            $xml .= '</a:tr>';
        }
        $xml .= '</a:tbl>';

        $id             = $this->nextId++;
        $this->shapes[] = '<p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="' . $id . '" name="' . self::esc($name) . '"/><p:cNvGraphicFramePr><a:graphicFrameLocks noGrp="1"/></p:cNvGraphicFramePr><p:nvPr/></p:nvGraphicFramePr>'
            . '<p:xfrm><a:off x="' . self::emu($x) . '" y="' . self::emu($y) . '"/><a:ext cx="' . self::emu(array_sum($widths)) . '" cy="' . self::emu($rowH * count($rows)) . '"/></p:xfrm>'
            . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/table">' . $xml . '</a:graphicData></a:graphic></p:graphicFrame>';
    }

    /** Numéro de diapositive, à l'emplacement prévu par la disposition du modèle. */
    public function slideNumber(int $number): void
    {
        $id             = $this->nextId++;
        $this->shapes[] = '<p:sp><p:nvSpPr><p:cNvPr id="' . $id . '" name="Numéro de diapositive"/><p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr><p:nvPr><p:ph type="sldNum" sz="quarter" idx="4294967295"/></p:nvPr></p:nvSpPr>'
            . '<p:spPr>' . self::xfrm(12.0, 7.0, 0.73, 0.3) . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>'
            . '<p:txBody><a:bodyPr/><a:lstStyle><a:lvl1pPr><a:defRPr sz="1000"><a:solidFill><a:schemeClr val="accent5"/></a:solidFill>'
            . '<a:latin typeface="' . self::FONT_LIGHT . '"/><a:ea typeface="' . self::FONT_LIGHT . '"/><a:cs typeface="' . self::FONT_LIGHT . '"/></a:defRPr></a:lvl1pPr></a:lstStyle>'
            . '<a:p><a:pPr algn="r"/><a:fld id="{F7021451-1387-4CA6-816F-3879F97B5CBC}" type="slidenum"><a:rPr lang="fr-FR"/><a:t>' . $number . '</a:t></a:fld><a:endParaRPr lang="fr-FR"/></a:p></p:txBody></p:sp>';
    }

    /** Notes de l'orateur (texte brut ; « \n » = nouveau paragraphe). */
    public function notes(string $text): void
    {
        $this->notes = trim($text);
    }

    // ------------------------------------------------------------------
    // Sortie (utilisée par Deck)
    // ------------------------------------------------------------------

    public function xml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            . '<p:cSld name="' . self::esc($this->name) . '"><p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            . '<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            . implode('', $this->shapes)
            . '</p:spTree></p:cSld><p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr></p:sld>';
    }

    /** @return array<string, array{type: string, target: string}> */
    public function relations(): array
    {
        return $this->rels;
    }

    public function getNotes(): string
    {
        return $this->notes;
    }

    // ------------------------------------------------------------------
    // Ajustement du texte (estimation, sans rendu)
    // ------------------------------------------------------------------

    /** Nombre de lignes occupées par le texte dans une largeur donnée. */
    public static function lines(string $text, float $w, float $size, bool $bold = false): int
    {
        $char = $size * ($bold ? self::CHAR_EM_BOLD : self::CHAR_EM_LIGHT) / 72;
        $max  = max(1, (int) floor($w / $char));
        $total = 0;
        foreach (explode("\n", $text) as $paragraph) {
            $count = 1;
            $line  = 0;
            foreach (preg_split('/\s+/u', trim($paragraph)) ?: [] as $word) {
                $len = mb_strlen($word);
                if ($line === 0) {
                    $line = $len;
                } elseif ($line + 1 + $len <= $max) {
                    $line += 1 + $len;
                } else {
                    $count++;
                    $line = $len;
                }
                while ($line > $max) {
                    $count++;
                    $line -= $max;
                }
            }
            $total += $count;
        }
        return $total;
    }

    /** Hauteur (pouces) d'un texte de $lines lignes. */
    public static function height(int $lines, float $size): float
    {
        return $lines * $size * self::LINE_HEIGHT / 72;
    }

    /**
     * Plus grande taille (de $size à $min, par pas de 1 pt) pour laquelle le texte tient ;
     * à la taille minimale, le texte est raccourci (« … ») pour tenir.
     *
     * @return array{0: string, 1: float} texte, taille
     */
    public static function fit(string $text, float $w, float $h, float $size, float $min, bool $bold = false): array
    {
        for ($sz = $size; $sz >= $min; $sz--) {
            if (self::height(self::lines($text, $w, $sz, $bold), $sz) <= $h + 0.001) {
                return [$text, $sz];
            }
        }
        return [self::truncate($text, $w, $h, $min, $bold), $min];
    }

    /** Raccourcit le texte (au mot près, avec « … ») pour qu'il tienne dans la boîte. */
    public static function truncate(string $text, float $w, float $h, float $size, bool $bold = false): string
    {
        $max = max(1, (int) floor($h * 72 / ($size * self::LINE_HEIGHT) + 0.001));
        if (self::lines($text, $w, $size, $bold) <= $max) {
            return $text;
        }
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        while (count($words) > 1) {
            array_pop($words);
            $candidate = rtrim(implode(' ', $words), ' ,;:.–-') . '…';
            if (self::lines($candidate, $w, $size, $bold) <= $max) {
                return $candidate;
            }
        }
        $char = $size * ($bold ? self::CHAR_EM_BOLD : self::CHAR_EM_LIGHT) / 72;
        return mb_substr($text, 0, max(1, (int) floor($w / $char) * $max - 1)) . '…';
    }

    /**
     * Liste à puces qui tient dans la boîte : taille réduite jusqu'à $min, chaque élément
     * limité à $maxLines lignes, puis éléments en trop remplacés par « + N autre(s) ».
     *
     * @param list<string> $items
     * @return array{0: list<string>, 1: float} éléments, taille
     */
    public static function fitBullets(array $items, float $w, float $h, float $size, float $min, float $after, int $maxLines = 3, string $more = '+ %d autre(s) (voir le rapport trimestriel)'): array
    {
        $inner  = $w - self::BULLET_INDENT;
        $height = static function (array $list, float $sz) use ($inner, $after): float {
            $total = 0.0;
            foreach ($list as $item) {
                $total += self::height(self::lines($item, $inner, $sz), $sz);
            }
            return $total + max(0, count($list) - 1) * $after / 72;
        };

        for ($sz = $size; $sz >= $min; $sz--) {
            if ($height($items, $sz) <= $h + 0.001) {
                return [$items, $sz];
            }
        }

        $limit = self::height($maxLines, $min);
        $items = array_map(static fn($i) => self::truncate($i, $inner, $limit, $min), $items);
        $count = count($items);
        for ($keep = $count; $keep >= 1; $keep--) {
            $list = array_slice($items, 0, $keep);
            if ($keep < $count) {
                $list[] = sprintf($more, $count - $keep);
            }
            if ($height($list, $min) <= $h + 0.001) {
                return [$list, $min];
            }
        }
        return [[sprintf($more, $count)], $min];
    }

    // ------------------------------------------------------------------
    // Outils
    // ------------------------------------------------------------------

    public static function emu(float $inches): int
    {
        return (int) round($inches * self::EMU);
    }

    /** Échappement XML ; retire les caractères interdits en XML 1.0. */
    public static function esc(string $text): string
    {
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** Couleur du thème (« accent1 ») ou hexadécimale (« E6E2DC »). */
    public static function color(string $color): string
    {
        return preg_match('/^[0-9A-Fa-f]{6}$/', $color)
            ? '<a:srgbClr val="' . strtoupper($color) . '"/>'
            : '<a:schemeClr val="' . self::esc($color) . '"/>';
    }

    private function relate(string $type, string $part): string
    {
        foreach ($this->rels as $rid => $rel) {
            if ($rel['type'] === $type && $rel['target'] === $part) {
                return $rid;
            }
        }
        $rid              = 'rId' . (count($this->rels) + 1);
        $this->rels[$rid] = ['type' => $type, 'target' => $part];
        return $rid;
    }

    private static function xfrm(float $x, float $y, float $w, float $h): string
    {
        return '<a:xfrm><a:off x="' . self::emu($x) . '" y="' . self::emu($y) . '"/><a:ext cx="' . self::emu($w) . '" cy="' . self::emu($h) . '"/></a:xfrm>';
    }

    /** @param array<string, mixed> $o */
    private static function paragraph(string $text, array $o): string
    {
        $size   = (int) round(((float) ($o['size'] ?? 12)) * 100);
        $bold   = !empty($o['bold']);
        $font   = $bold ? self::FONT_BOLD : self::FONT_LIGHT;
        $after  = isset($o['after']) ? '<a:spcAft><a:spcPts val="' . (int) round($o['after'] * 100) . '"/></a:spcAft>' : '';
        $align  = ' algn="' . ($o['align'] ?? 'l') . '"';
        $ppr    = !empty($o['bullet'])
            ? '<a:pPr marL="' . self::emu(self::BULLET_INDENT) . '" indent="-' . self::emu(self::BULLET_INDENT) . '"' . $align . '>' . $after . '<a:buSzPct val="100000"/><a:buChar char="&#x2022;"/></a:pPr>'
            : '<a:pPr marL="0" indent="0"' . $align . '>' . $after . '<a:buNone/></a:pPr>';
        $rpr    = '<a:rPr lang="fr-FR" sz="' . $size . '" b="' . ($bold ? 1 : 0) . '"' . (isset($o['spc']) ? ' spc="' . (int) $o['spc'] . '"' : '') . ' dirty="0">'
            . '<a:solidFill>' . self::color((string) ($o['color'] ?? 'tx1')) . '</a:solidFill>'
            . '<a:latin typeface="' . $font . '"/><a:ea typeface="' . $font . '"/><a:cs typeface="' . $font . '"/></a:rPr>';

        $runs = [];
        foreach (explode("\n", $text) as $line) {
            $runs[] = '<a:r>' . $rpr . '<a:t>' . self::esc($line) . '</a:t></a:r>';
        }
        return '<a:p>' . $ppr . implode('<a:br>' . $rpr . '</a:br>', $runs) . '<a:endParaRPr lang="fr-FR" sz="' . $size . '" dirty="0"/></a:p>';
    }
}
