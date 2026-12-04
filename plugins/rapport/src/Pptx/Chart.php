<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport\Pptx;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * Graphiques PowerPoint natifs (DrawingML Chart), dans le style du modèle COMEX :
 * police du thème, libellés gris 5F5F66, pas de cadre, valeurs affichées.
 *
 * Chaque graphique est livré avec son classeur incorporé (PhpSpreadsheet, fourni par
 * GLPI), pour que « Modifier les données » fonctionne dans PowerPoint.
 *
 * Série : ['name' => 'Ouverts', 'color' => 'F58436', 'values' => [9, 8, 14]].
 */
final class Chart
{
    private const AXIS_CAT = 1001;
    private const AXIS_VAL = 1002;

    /**
     * Histogramme groupé (vertical) ou barres horizontales.
     *
     * @param list<string>                                                  $categories
     * @param list<array{name: string, color: string, values: list<float|int>}> $series
     * @return array{xml: string, workbook: ?string}
     */
    public static function bar(array $categories, array $series, bool $horizontal = false, bool $legend = true): array
    {
        $xml = '<c:barChart><c:barDir val="' . ($horizontal ? 'bar' : 'col') . '"/><c:grouping val="clustered"/><c:varyColors val="0"/>';
        foreach ($series as $i => $serie) {
            $xml .= '<c:ser><c:idx val="' . $i . '"/><c:order val="' . $i . '"/>' . self::serieName($i, $serie['name'])
                . '<c:spPr><a:solidFill>' . Slide::color($serie['color']) . '</a:solidFill></c:spPr><c:invertIfNegative val="0"/>'
                . self::labels('5F5F66', false, 'outEnd')
                . self::categories($categories) . self::values($i, $serie['values']) . '</c:ser>';
        }
        $xml .= '<c:gapWidth val="' . ($horizontal ? 45 : 60) . '"/><c:axId val="' . self::AXIS_CAT . '"/><c:axId val="' . self::AXIS_VAL . '"/></c:barChart>'
            . self::catAxis($horizontal ? 'l' : 'b', $horizontal)
            . self::valAxis($horizontal ? 'b' : 'l', true);

        return [
            'xml'      => self::space($xml, $legend && count($series) > 1 ? 'b' : null),
            'workbook' => self::workbook($categories, $series),
        ];
    }

    /**
     * Anneau, une couleur par part, légende à droite.
     *
     * @param list<string>    $categories
     * @param list<float|int> $values
     * @param list<string>    $colors
     * @return array{xml: string, workbook: ?string}
     */
    public static function doughnut(array $categories, array $values, array $colors, string $name): array
    {
        $white = '<a:ln w="19050"><a:solidFill><a:srgbClr val="FFFFFF"/></a:solidFill></a:ln>';
        $xml   = '<c:doughnutChart><c:varyColors val="1"/><c:ser><c:idx val="0"/><c:order val="0"/>' . self::serieName(0, $name)
            . '<c:spPr>' . $white . '</c:spPr>';
        foreach ($categories as $i => $category) {
            $xml .= '<c:dPt><c:idx val="' . $i . '"/><c:bubble3D val="0"/><c:spPr><a:solidFill>' . Slide::color($colors[$i % count($colors)]) . '</a:solidFill>' . $white . '</c:spPr></c:dPt>';
        }
        $xml .= self::labels('FFFFFF', true, null) . self::categories($categories) . self::values(0, $values)
            . '</c:ser><c:firstSliceAng val="0"/><c:holeSize val="58"/></c:doughnutChart>';

        return [
            'xml'      => self::space($xml, 'r'),
            'workbook' => self::workbook($categories, [['name' => $name, 'values' => $values]]),
        ];
    }

    /**
     * Courbes avec marqueurs ; axe des valeurs borné (ex. disponibilité de 99,5 à 100,1 %).
     *
     * @param list<string>                                                  $categories
     * @param list<array{name: string, color: string, values: list<float|int>}> $series
     * @return array{xml: string, workbook: ?string}
     */
    public static function line(array $categories, array $series, float $min, float $max, string $format = '0.0'): array
    {
        $xml = '<c:lineChart><c:grouping val="standard"/><c:varyColors val="0"/>';
        foreach ($series as $i => $serie) {
            $color = Slide::color($serie['color']);
            $xml  .= '<c:ser><c:idx val="' . $i . '"/><c:order val="' . $i . '"/>' . self::serieName($i, $serie['name'])
                . '<c:spPr><a:ln w="38100" cap="rnd"><a:solidFill>' . $color . '</a:solidFill><a:prstDash val="solid"/><a:round/></a:ln></c:spPr>'
                . '<c:marker><c:symbol val="circle"/><c:size val="9"/><c:spPr><a:solidFill>' . $color . '</a:solidFill><a:ln w="9525"><a:solidFill>' . $color . '</a:solidFill></a:ln></c:spPr></c:marker>'
                . self::categories($categories) . self::values($i, $serie['values']) . '<c:smooth val="0"/></c:ser>';
        }
        $xml .= '<c:marker val="1"/><c:axId val="' . self::AXIS_CAT . '"/><c:axId val="' . self::AXIS_VAL . '"/></c:lineChart>'
            . self::catAxis('b', false)
            . self::valAxis('l', false, $min, $max, $format);

        return [
            'xml'      => self::space($xml, 'b'),
            'workbook' => self::workbook($categories, $series),
        ];
    }

    // ------------------------------------------------------------------
    // Fragments
    // ------------------------------------------------------------------

    private static function space(string $plot, ?string $legend): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<c:date1904 val="0"/><c:lang val="fr-FR"/><c:roundedCorners val="0"/><c:chart><c:autoTitleDeleted val="1"/><c:plotArea><c:layout/>'
            . $plot
            . '<c:spPr><a:noFill/><a:ln><a:noFill/></a:ln></c:spPr></c:plotArea>'
            . ($legend !== null ? '<c:legend><c:legendPos val="' . $legend . '"/><c:overlay val="0"/>' . self::txPr(1200, '111111') . '</c:legend>' : '')
            . '<c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/></c:chart>'
            . '<c:spPr><a:noFill/><a:ln><a:noFill/></a:ln></c:spPr>' . self::txPr(1200, '111111')
            . '<c:externalData r:id="rId1"><c:autoUpdate val="0"/></c:externalData></c:chartSpace>';
    }

    private static function txPr(int $size, string $color, bool $bold = false): string
    {
        return '<c:txPr><a:bodyPr/><a:lstStyle/><a:p><a:pPr><a:defRPr sz="' . $size . '" b="' . ($bold ? 1 : 0) . '">'
            . '<a:solidFill><a:srgbClr val="' . $color . '"/></a:solidFill><a:latin typeface="+mn-lt"/><a:ea typeface="+mn-lt"/><a:cs typeface="+mn-lt"/>'
            . '</a:defRPr></a:pPr><a:endParaRPr lang="fr-FR"/></a:p></c:txPr>';
    }

    private static function labels(string $color, bool $bold, ?string $position): string
    {
        return '<c:dLbls><c:numFmt formatCode="General" sourceLinked="0"/><c:spPr><a:noFill/><a:ln><a:noFill/></a:ln></c:spPr>'
            . self::txPr(1200, $color === '5F5F66' ? '111111' : $color, $bold)
            . ($position !== null ? '<c:dLblPos val="' . $position . '"/>' : '')
            . '<c:showLegendKey val="0"/><c:showVal val="1"/><c:showCatName val="0"/><c:showSerName val="0"/><c:showPercent val="0"/><c:showBubbleSize val="0"/><c:showLeaderLines val="0"/></c:dLbls>';
    }

    private static function serieName(int $i, string $name): string
    {
        return '<c:tx><c:strRef><c:f>Sheet1!$' . self::column($i + 1) . '$1</c:f><c:strCache><c:ptCount val="1"/><c:pt idx="0"><c:v>' . Slide::esc($name) . '</c:v></c:pt></c:strCache></c:strRef></c:tx>';
    }

    /** @param list<string> $categories */
    private static function categories(array $categories): string
    {
        $xml = '<c:cat><c:strRef><c:f>Sheet1!$A$2:$A$' . (count($categories) + 1) . '</c:f><c:strCache><c:ptCount val="' . count($categories) . '"/>';
        foreach ($categories as $i => $category) {
            $xml .= '<c:pt idx="' . $i . '"><c:v>' . Slide::esc($category) . '</c:v></c:pt>';
        }
        return $xml . '</c:strCache></c:strRef></c:cat>';
    }

    /** @param list<float|int> $values */
    private static function values(int $i, array $values): string
    {
        $col = self::column($i + 1);
        $xml = '<c:val><c:numRef><c:f>Sheet1!$' . $col . '$2:$' . $col . '$' . (count($values) + 1) . '</c:f><c:numCache><c:formatCode>General</c:formatCode><c:ptCount val="' . count($values) . '"/>';
        foreach (array_values($values) as $j => $value) {
            $xml .= '<c:pt idx="' . $j . '"><c:v>' . self::number($value) . '</c:v></c:pt>';
        }
        return $xml . '</c:numCache></c:numRef></c:val>';
    }

    private static function catAxis(string $position, bool $reverse): string
    {
        return '<c:catAx><c:axId val="' . self::AXIS_CAT . '"/><c:scaling><c:orientation val="' . ($reverse ? 'maxMin' : 'minMax') . '"/></c:scaling>'
            . '<c:delete val="0"/><c:axPos val="' . $position . '"/><c:numFmt formatCode="General" sourceLinked="1"/>'
            . '<c:majorTickMark val="none"/><c:minorTickMark val="none"/><c:tickLblPos val="low"/>'
            . '<c:spPr><a:ln w="9525"><a:solidFill><a:srgbClr val="BFBFBF"/></a:solidFill></a:ln></c:spPr>' . self::txPr(1200, '5F5F66')
            . '<c:crossAx val="' . self::AXIS_VAL . '"/><c:crosses val="autoZero"/><c:auto val="1"/><c:lblAlgn val="ctr"/><c:lblOffset val="100"/><c:noMultiLvlLbl val="1"/></c:catAx>';
    }

    private static function valAxis(string $position, bool $hidden, ?float $min = null, ?float $max = null, string $format = 'General'): string
    {
        return '<c:valAx><c:axId val="' . self::AXIS_VAL . '"/><c:scaling><c:orientation val="minMax"/>'
            . ($max !== null ? '<c:max val="' . self::number($max) . '"/>' : '') . ($min !== null ? '<c:min val="' . self::number($min) . '"/>' : '') . '</c:scaling>'
            . '<c:delete val="' . ($hidden ? 1 : 0) . '"/><c:axPos val="' . $position . '"/>'
            . ($hidden ? '' : '<c:majorGridlines><c:spPr><a:ln w="6350"><a:solidFill><a:srgbClr val="E6E2DC"/></a:solidFill></a:ln></c:spPr></c:majorGridlines>')
            . '<c:numFmt formatCode="' . Slide::esc($format) . '" sourceLinked="0"/><c:majorTickMark val="none"/><c:minorTickMark val="none"/><c:tickLblPos val="nextTo"/>'
            . '<c:spPr><a:ln><a:noFill/></a:ln></c:spPr>' . self::txPr(1100, '5F5F66')
            . '<c:crossAx val="' . self::AXIS_CAT . '"/><c:crosses val="autoZero"/><c:crossBetween val="between"/></c:valAx>';
    }

    // ------------------------------------------------------------------
    // Classeur incorporé
    // ------------------------------------------------------------------

    /**
     * Classeur des données (catégories en A, une série par colonne). Null si
     * PhpSpreadsheet échoue : le graphique s'affiche quand même (valeurs en cache).
     *
     * @param list<string>                                            $categories
     * @param list<array{name: string, values: list<float|int>}>       $series
     */
    private static function workbook(array $categories, array $series): ?string
    {
        if (!class_exists(Spreadsheet::class)) {
            return null;
        }
        $file = tempnam(defined('GLPI_TMP_DIR') ? GLPI_TMP_DIR : sys_get_temp_dir(), 'rapport-chart-');
        if ($file === false) {
            return null;
        }
        try {
            $book  = new Spreadsheet();
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('Sheet1');
            foreach ($series as $i => $serie) {
                $sheet->setCellValue(self::column($i + 1) . '1', $serie['name']);
            }
            foreach ($categories as $r => $category) {
                $sheet->setCellValueExplicit('A' . ($r + 2), $category, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                foreach ($series as $i => $serie) {
                    $sheet->setCellValue(self::column($i + 1) . ($r + 2), $serie['values'][$r] ?? null);
                }
            }
            (new Xlsx($book))->save($file);
            $bytes = file_get_contents($file);
            return $bytes === false ? null : $bytes;
        } catch (Throwable) {
            return null;
        } finally {
            @unlink($file);
        }
    }

    private static function column(int $index): string
    {
        return chr(ord('A') + $index);
    }

    private static function number(float|int $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.') ?: '0';
    }
}
