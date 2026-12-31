<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * Import d'un parc (GLPI 12) : le fichier Excel. Un onglet par famille d'équipements, un
 * équipement par ligne.
 *
 *  - modèle à remplir : créé à la demande, avec les listes de l'application (types, fabricants,
 *    statuts). Il part chez les clients : il ne contient que des valeurs communes à toutes les
 *    entités, jamais un lieu, un utilisateur ou un nom de client ;
 *  - lecture : onglets et colonnes sont reconnus par leur nom, sans tenir compte des accents ni des
 *    majuscules, en français et en anglais, dans n'importe quel ordre. Aucune formule n'est
 *    calculée : la dernière valeur enregistrée par Excel est lue.
 *
 * Le contrôle des lignes et la création des équipements : PluginCustombrandingAssetloader.
 */
class PluginCustombrandingAssetsheet
{
    /** Équipements par fichier : l'import se fait en une seule requête. */
    public const MAX_ROWS = 1000;

    /** Taille du fichier, et de son contenu une fois décompressé (un .xlsx est une archive ZIP). */
    public const MAX_BYTES          = 5242880;
    private const MAX_UNZIPPED_BYTES = 104857600;

    /** La ligne des titres est cherchée dans les premières lignes : un client peut ajouter un titre au-dessus. */
    private const MAX_HEADER_LINE = 10;
    private const MAX_COLUMNS     = 40;

    /** Dernière ligne lue : au-delà, les lignes ne sont pas chargées en mémoire. */
    private const MAX_LINE = 5000;

    /** Valeurs proposées par liste du modèle. */
    private const MAX_LIST = 500;

    /** Un type d'ordinateur dont le nom contient un de ces mots est un serveur (même règle que le plugin perimetre). */
    public const SERVER_PATTERN = '/serveur|server|virtu/i';

    /** Familles : type GLPI, et autres noms d'onglet reconnus. */
    private const FAMILIES = [
        'workstation' => ['Computer', ['postes', 'poste', 'postes de travail', 'pc', 'ordinateurs', 'ordinateur', 'portables', 'workstations', 'computers', 'computer']],
        'server'      => ['Computer', ['serveurs', 'serveur', 'servers', 'server', 'machines virtuelles', 'vm']],
        'network'     => ['NetworkEquipment', ['reseau', 'materiel reseau', 'materiels reseau', 'equipements reseau', 'switchs', 'network', 'network devices']],
        'printer'     => ['Printer', ['imprimantes', 'imprimante', 'copieurs', 'printers', 'printer']],
        'phone'       => ['Phone', ['telephones', 'telephone', 'telephonie', 'phones', 'phone']],
        'monitor'     => ['Monitor', ['moniteurs', 'moniteur', 'ecrans', 'ecran', 'monitors', 'monitor', 'screens']],
        'peripheral'  => ['Peripheral', ['peripheriques', 'peripherique', 'devices', 'peripherals', 'peripheral']],
        'software'    => [PluginCustombrandingAssetmenu::SOFTWARE, ['software', 'applications', 'application', 'applicatifs', 'applicatif', 'appliances', 'appliance']],
    ];

    /** Colonnes de l'onglet « Software » : celles de la fiche d'une application (PluginCustombrandingSoftwarefields). */
    private const SOFTWARE_COLUMNS = ['name', 'serial', 'type', 'manufacturer', 'state', 'comment'];

    /** Colonnes, dans l'ordre du modèle : largeur, et autres titres reconnus. */
    private const COLUMNS = [
        'name'         => [28, ['nom', 'name', 'hostname', 'nom de la machine', 'nom du poste', 'nom de l equipement', 'designation']],
        'serial'       => [24, ['numero de serie', 'n de serie', 'no de serie', 'serie', 'serial number', 'serial', 's n', 'sn']],
        'otherserial'  => [22, ['numero d inventaire', 'n d inventaire', 'no d inventaire', 'inventaire', 'inventory number', 'asset tag']],
        'type'         => [22, ['type', 'types']],
        'manufacturer' => [22, ['fabricant', 'marque', 'constructeur', 'manufacturer', 'brand']],
        'model'        => [28, ['modele', 'model']],
        'location'     => [28, ['lieu', 'emplacement', 'localisation', 'site', 'location']],
        'state'        => [18, ['statut', 'etat', 'status', 'state']],
        'user'         => [26, ['utilisateur', 'user', 'affecte a', 'attribue a']],
        'comment'      => [40, ['commentaires', 'commentaire', 'remarques', 'remarque', 'observations', 'comments', 'comment', 'notes']],
    ];

    // ---------------------------------------------------------------------------------------
    // Familles et colonnes
    // ---------------------------------------------------------------------------------------

    /**
     * Familles proposées : celles dont le type n'est pas masqué du menu.
     *
     * @return array<string, array{itemtype: string, label: string}>
     */
    public static function getFamilies(): array
    {
        $visible = array_flip(PluginCustombrandingMenu::visibleTypes(array_values(array_unique(array_column(self::FAMILIES, 0)))));

        $families = [];
        foreach (self::FAMILIES as $key => [$itemtype]) {
            if (isset($visible[$itemtype])) {
                $families[$key] = ['itemtype' => $itemtype, 'label' => self::getFamilyLabel($key, $itemtype)];
            }
        }
        return $families;
    }

    private static function getFamilyLabel(string $key, string $itemtype): string
    {
        switch ($key) {
            case 'workstation':
                return __('Workstations', 'custombranding');
            case 'server':
                return __('Servers', 'custombranding');
            case 'software':
                return PluginCustombrandingAssetmenu::getTypeLabel($itemtype);
        }
        return $itemtype::getTypeName(Session::getPluralNumber());
    }

    /**
     * @param string $family famille de l'onglet, vide : toutes les colonnes
     *
     * @return array<string, string> colonne => titre
     */
    public static function getColumns(string $family = ''): array
    {
        $columns = [
            'name'         => __('Name'),
            'serial'       => __('Serial number'),
            'otherserial'  => __('Inventory number'),
            'type'         => _n('Type', 'Types', 1),
            'manufacturer' => _n('Manufacturer', 'Manufacturers', 1),
            'model'        => _n('Model', 'Models', 1),
            'location'     => _n('Location', 'Locations', 1),
            'state'        => __('Status'),
            'user'         => _n('User', 'Users', 1),
            'comment'      => __('Comments'),
        ];
        return $family === 'software' ? array_intersect_key($columns, array_flip(self::SOFTWARE_COLUMNS)) : $columns;
    }

    /**
     * Forme d'un texte utilisée pour comparer : sans accents, majuscules ni ponctuation.
     *
     * @param string $text
     *
     * @return string
     */
    public static function normalize(string $text): string
    {
        static $transliterator = null;
        $transliterator = $transliterator ?? \Transliterator::create('Any-Latin; Latin-ASCII; Lower()');

        $text  = str_replace(['°', 'º', '№'], ' ', $text);
        $ascii = $transliterator !== null ? $transliterator->transliterate($text) : false;
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $ascii !== false ? $ascii : mb_strtolower($text)));
    }

    // ---------------------------------------------------------------------------------------
    // Modèle à remplir
    // ---------------------------------------------------------------------------------------

    /**
     * @return string contenu du fichier .xlsx
     */
    public static function buildTemplate(): string
    {
        $families = self::getFamilies();
        $lists    = self::getLists(array_column($families, 'itemtype'));

        $book = new Spreadsheet();
        $book->getProperties()->setCreator('')->setLastModifiedBy('')->setTitle(__('Equipment to import', 'custombranding'));
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);

        self::writeHelp($book->getActiveSheet(), $families);

        // Valeurs proposées, dans un onglet caché : une colonne par liste.
        $source = new Worksheet($book, self::sheetTitle(__('Lists', 'custombranding')));
        $ranges = [];
        foreach (array_filter($lists) as $key => $values) {
            $letter = Coordinate::stringFromColumnIndex(count($ranges) + 1);
            foreach ($values as $index => $value) {
                $source->setCellValueExplicit($letter . ($index + 1), $value, DataType::TYPE_STRING);
            }
            $ranges[$key] = "'" . str_replace("'", "''", $source->getTitle()) . "'!\$" . $letter . '$1:$' . $letter . '$' . count($values);
        }

        foreach ($families as $family => $description) {
            $sheet = new Worksheet($book, self::sheetTitle($description['label']));
            $book->addSheet($sheet);
            self::writeFamily($sheet, $family, $description['itemtype'], $ranges);
        }

        $book->addSheet($source);
        $source->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
        $book->setActiveSheetIndex(0);

        $path = self::createTemporaryPath('xlsx');
        try {
            (new XlsxWriter($book))->save($path);
            return (string) file_get_contents($path);
        } finally {
            $book->disconnectWorksheets();
            @unlink($path);
        }
    }

    /**
     * Onglet d'une famille : titres, colonnes en texte (Excel garde ainsi les zéros au début d'un
     * numéro de série), listes déroulantes.
     *
     * @param Worksheet             $sheet
     * @param string                $family
     * @param string                $itemtype
     * @param array<string, string> $ranges liste => plage de l'onglet caché
     *
     * @return void
     */
    private static function writeFamily(Worksheet $sheet, string $family, string $itemtype, array $ranges): void
    {
        $columns = self::getColumns($family);
        $last    = Coordinate::stringFromColumnIndex(count($columns));
        $sheet->getStyle('A1:' . $last . '1048576')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

        $index = 0;
        foreach ($columns as $column => $label) {
            $letter = Coordinate::stringFromColumnIndex(++$index);
            $sheet->setCellValueExplicit($letter . '1', $label . ($column === 'name' ? ' *' : ''), DataType::TYPE_STRING);
            $sheet->getColumnDimension($letter)->setWidth(self::COLUMNS[$column][0]);

            $list = $column === 'type' ? 'type:' . $family : $column;
            if (isset($ranges[$list])) {
                // Un statut se choisit dans la liste ; un type ou un fabricant peut être nouveau.
                $strict     = $column === 'state';
                $validation = new DataValidation();
                $validation->setType(DataValidation::TYPE_LIST)
                    ->setErrorStyle(DataValidation::STYLE_STOP)
                    ->setAllowBlank(true)
                    ->setShowDropDown(true)
                    ->setShowErrorMessage($strict)
                    ->setErrorTitle($label)
                    ->setError(__('Choose a value from the list.', 'custombranding'))
                    ->setFormula1($ranges[$list]);
                $sheet->setDataValidation($letter . '2:' . $letter . (self::MAX_ROWS + 1), $validation);
            }
        }

        self::paintTitles($sheet, 'A1:' . $last . '1');
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->freezePane('B2');
    }

    /**
     * Premier onglet : comment remplir le fichier.
     *
     * @param Worksheet $sheet
     * @param array     $families
     *
     * @return void
     */
    private static function writeHelp(Worksheet $sheet, array $families): void
    {
        $sheet->setTitle(self::sheetTitle(__('Instructions', 'custombranding')));
        $sheet->setShowGridlines(false);
        $sheet->getColumnDimension('A')->setWidth(26);
        $sheet->getColumnDimension('B')->setWidth(95);

        $columns = self::getColumns();
        $lines   = [
            [__('Equipment to import', 'custombranding'), ''],
            ['', ''],
            [__('How to fill in', 'custombranding'), sprintf(__('One tab per kind of equipment, one piece of equipment per line. Leave empty the tabs you do not need. %d pieces of equipment at most per file.', 'custombranding'), self::MAX_ROWS)],
            ['', __('Do not rename the tabs nor the column titles.', 'custombranding')],
            ['', ''],
            [__('Column', 'custombranding'), __('What to write', 'custombranding')],
            [$columns['name'] . ' *', __('Required. Name of the equipment, for example PC-ACCUEIL-01.', 'custombranding')],
            [$columns['serial'], __('Recommended: a serial number that is already known is not imported twice.', 'custombranding')],
            [$columns['otherserial'], __('Number of your own label, if you have one.', 'custombranding')],
            [$columns['type'], __('Choose from the list, or write a new type (Laptop, Switch, Firewall…).', 'custombranding')],
            [$columns['manufacturer'], __('Choose from the list, or write a new manufacturer.', 'custombranding')],
            [$columns['model'], __('Commercial name of the model.', 'custombranding')],
            [$columns['location'], __('Site, building or room. To specify a room inside a site: Site > Room.', 'custombranding')],
            [$columns['state'], __('Choose from the list.', 'custombranding')],
            [$columns['user'], __('Login, e-mail address, or first name and last name.', 'custombranding')],
            [$columns['comment'], __('Anything useful to know.', 'custombranding')],
        ];
        foreach ($lines as $index => $texts) {
            $sheet->setCellValueExplicit('A' . ($index + 1), $texts[0], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B' . ($index + 1), $texts[1], DataType::TYPE_STRING);
        }

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->getStyle('A3:A' . count($lines))->getFont()->setBold(true);
        $sheet->getStyle('A1:B' . count($lines))->getAlignment()->setWrapText(true)->setVertical('top');
        $sheet->getStyle('A1')->getAlignment()->setWrapText(false);
        self::paintTitles($sheet, 'A6:B6');
    }

    private static function paintTitles(Worksheet $sheet, string $range): void
    {
        $background = PluginCustombrandingToolbox::normalizeColor(PluginCustombrandingConfig::get('color_menu_bg'));
        $background = is_string($background) && $background !== '' ? $background : '#2f3f64';

        $style = $sheet->getStyle($range);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(ltrim($background, '#'));
        $style->getFont()->setBold(true)->getColor()->setRGB(ltrim(PluginCustombrandingToolbox::getContrastColor($background), '#'));
        $style->getAlignment()->setVertical('center');
    }

    /**
     * Valeurs proposées dans le modèle.
     *
     * @param string[] $itemtypes
     *
     * @return array<string, string[]>
     */
    private static function getLists(array $itemtypes): array
    {
        $lists = [
            'manufacturer' => self::getNames('glpi_manufacturers'),
            // Un statut peut appartenir à l'entité d'un client : seuls ceux de tous sont proposés.
            'state'        => self::getNames('glpi_states', ['entities_id' => 0, 'is_recursive' => 1], 'completename'),
        ];
        foreach (self::FAMILIES as $family => [$itemtype]) {
            if (!in_array($itemtype, $itemtypes, true)) {
                continue;
            }
            $names = self::getNames(getTableForItemType($itemtype . 'Type'));
            if ($itemtype === 'Computer') {
                $names = array_values(preg_grep(self::SERVER_PATTERN, $names, $family === 'server' ? 0 : PREG_GREP_INVERT));
            }
            $lists['type:' . $family] = $names;
        }
        return $lists;
    }

    /**
     * @param string $table
     * @param array  $where
     * @param string $field
     *
     * @return string[]
     */
    private static function getNames(string $table, array $where = [], string $field = 'name'): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $names = [];
        foreach ($DB->request(['SELECT' => [$field], 'DISTINCT' => true, 'FROM' => $table, 'WHERE' => $where, 'ORDER' => $field, 'LIMIT' => self::MAX_LIST]) as $row) {
            $name = trim((string) $row[$field]);
            if ($name !== '') {
                $names[] = $name;
            }
        }
        return $names;
    }

    /** Nom d'onglet accepté par Excel : 31 caractères, sans caractère réservé ni apostrophe au bord. */
    private static function sheetTitle(string $label): string
    {
        return trim(mb_substr(trim(str_replace(['[', ']', ':', '*', '?', '/', '\\'], ' ', $label)), 0, 31), " '");
    }

    /**
     * @param string $extension
     *
     * @return string fichier du dossier temporaire de GLPI, vidé par sa tâche automatique « temp »
     */
    public static function createTemporaryPath(string $extension): string
    {
        return GLPI_TMP_DIR . '/custombranding_import_' . bin2hex(random_bytes(16)) . '.' . $extension;
    }

    // ---------------------------------------------------------------------------------------
    // Lecture
    // ---------------------------------------------------------------------------------------

    /**
     * Le fichier est-il un classeur .xlsx de taille raisonnable ?
     *
     * @param string $path
     *
     * @return bool
     */
    public static function isWorkbook(string $path): bool
    {
        $zip = new ZipArchive();
        if (!is_file($path) || filesize($path) > self::MAX_BYTES || $zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }
        $total = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $total += (int) ($zip->statIndex($index)['size'] ?? 0);
        }
        $is_workbook = $zip->locateName('[Content_Types].xml') !== false && $zip->locateName('xl/workbook.xml') !== false;
        $zip->close();
        return $is_workbook && $total <= self::MAX_UNZIPPED_BYTES;
    }

    /**
     * Lignes remplies du fichier.
     *
     * @param string $path
     *
     * @return array{rows: array<int, array{family: string, line: int, values: array<string, string>}>, notices: string[]}
     *
     * @throws RuntimeException message affiché à l'utilisateur
     */
    public static function read(string $path): array
    {
        if (!self::isWorkbook($path)) {
            throw new RuntimeException(__('This file is not an Excel workbook (.xlsx), or it is too large.', 'custombranding'));
        }

        $reader = new XlsxReader();
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class (self::MAX_LINE, self::MAX_COLUMNS) implements IReadFilter {
            private $max_line;
            private $max_column;

            public function __construct(int $max_line, int $max_column)
            {
                $this->max_line   = $max_line;
                $this->max_column = $max_column;
            }

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= $this->max_line && Coordinate::columnIndexFromString($columnAddress) <= $this->max_column;
            }
        });

        try {
            $book = $reader->load($path);
        } catch (\Throwable $e) {
            throw new RuntimeException(__('This file cannot be read. Open it in Excel, save it again as .xlsx, then retry.', 'custombranding'), 0, $e);
        }

        try {
            return self::readBook($book);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private static function readBook(Spreadsheet $book): array
    {
        $families = self::getFamilies();
        $tabs     = [];
        foreach ($families as $family => $description) {
            foreach (array_merge([$description['label'], self::sheetTitle($description['label'])], self::FAMILIES[$family][1]) as $name) {
                $tabs[self::normalize($name)] = $family;
            }
        }
        $ours = array_map([self::class, 'normalize'], [__('Instructions', 'custombranding'), __('Lists', 'custombranding'), 'Instructions', 'Lists', "Mode d'emploi", 'Listes']);

        $rows    = [];
        $notices = [];
        $found   = false;
        foreach ($book->getAllSheets() as $sheet) {
            $title  = self::normalize($sheet->getTitle());
            $family = $tabs[$title] ?? null;
            if ($family === null) {
                if (!in_array($title, $ours, true) && $sheet->getHighestDataRow() > 1) {
                    $notices[] = sprintf(__('Tab "%s" ignored: its name is not one of the template.', 'custombranding'), $sheet->getTitle());
                }
                continue;
            }
            $found = true;

            [$line, $columns, $unknown] = self::findTitles($sheet, $family);
            if ($columns === []) {
                if ($sheet->getHighestDataRow() > 1) {
                    $notices[] = sprintf(__('Tab "%s" ignored: no "Name" column found.', 'custombranding'), $sheet->getTitle());
                }
                continue;
            }
            if ($unknown !== []) {
                $notices[] = sprintf(__('Tab "%1$s", columns ignored: %2$s.', 'custombranding'), $sheet->getTitle(), implode(', ', $unknown));
            }

            $highest = $sheet->getHighestDataRow();
            if ($highest >= self::MAX_LINE) {
                throw new RuntimeException(self::tooManyMessage());
            }
            while (++$line <= $highest) {
                $values = [];
                foreach ($columns as $index => $column) {
                    $values[$column] = self::readCell($sheet, $index, $line, $column === 'comment');
                }
                if (implode('', $values) === '') {
                    continue;
                }
                $rows[] = ['family' => $family, 'line' => $line, 'values' => $values + array_fill_keys(array_keys(self::COLUMNS), '')];
                if (count($rows) > self::MAX_ROWS) {
                    throw new RuntimeException(self::tooManyMessage());
                }
            }
        }

        if (!$found) {
            throw new RuntimeException(sprintf(
                __('No known tab in this file. Expected tabs: %s.', 'custombranding'),
                implode(', ', array_column($families, 'label'))
            ));
        }
        return ['rows' => $rows, 'notices' => $notices];
    }

    private static function tooManyMessage(): string
    {
        return sprintf(__('This file has more than %d lines: split it into several files.', 'custombranding'), self::MAX_ROWS);
    }

    /**
     * Ligne des titres : la première qui a une colonne « Nom ».
     *
     * @param Worksheet $sheet
     * @param string    $family
     *
     * @return array{0: int, 1: array<int, string>, 2: string[]} ligne, [n° de colonne => colonne], titres inconnus
     */
    private static function findTitles(Worksheet $sheet, string $family): array
    {
        $known = [];
        foreach (self::getColumns($family) as $column => $label) {
            foreach (array_merge(self::COLUMNS[$column][1], [$label]) as $name) {
                $known[self::normalize($name)] = $column;
            }
        }

        $last_line   = min(self::MAX_HEADER_LINE, $sheet->getHighestDataRow());
        $last_column = min(self::MAX_COLUMNS, Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
        for ($line = 1; $line <= $last_line; $line++) {
            $columns = [];
            $unknown = [];
            for ($index = 1; $index <= $last_column; $index++) {
                $title  = self::readCell($sheet, $index, $line, false);
                $column = $known[self::normalize($title)] ?? null;
                if ($column !== null && !in_array($column, $columns, true)) {
                    $columns[$index] = $column;
                } elseif ($title !== '') {
                    $unknown[] = $title;
                }
            }
            if (in_array('name', $columns, true)) {
                return [$line, $columns, $unknown];
            }
        }
        return [0, [], []];
    }

    /**
     * Texte d'une cellule. Un nombre est écrit en entier (un numéro de série saisi dans une cellule
     * au format « Nombre » ne devient pas 1,23E+15) ; une formule n'est jamais calculée.
     *
     * @param Worksheet $sheet
     * @param int       $column
     * @param int       $line
     * @param bool      $multiline garder les retours à la ligne
     *
     * @return string
     */
    private static function readCell(Worksheet $sheet, int $column, int $line, bool $multiline): string
    {
        $address = [$column, $line];
        if (!$sheet->cellExists($address)) {
            return '';
        }
        /** @var Cell $cell */
        $cell  = $sheet->getCell($address);
        $value = $cell->getDataType() === DataType::TYPE_FORMULA ? $cell->getOldCalculatedValue() : $cell->getValue();

        if (is_float($value) && floor($value) === $value && abs($value) < 1e18) {
            $value = sprintf('%.0f', $value);
        }
        if (is_bool($value) || $cell->getDataType() === DataType::TYPE_ERROR) {
            return '';
        }
        $value = str_replace(["\r\n", "\r", "\u{00A0}", "\u{202F}"], ["\n", "\n", ' ', ' '], (string) $value);
        $value = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $value);
        return trim((string) preg_replace($multiline ? '/[ \t]+/' : '/\s+/u', ' ', $value));
    }
}
