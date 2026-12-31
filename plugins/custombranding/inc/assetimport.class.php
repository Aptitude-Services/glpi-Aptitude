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

/**
 * « Importer un parc » (GLPI 12, menu Parc) : crée les équipements d'un client depuis un fichier
 * Excel rempli à part, au lieu de les saisir un par un.
 *
 *  1. choix du client, du contrat et du fichier (PluginCustombrandingAssetsheet) ;
 *  2. aperçu : ce que deviendra chaque ligne (PluginCustombrandingAssetloader::check()). Rien n'est
 *     encore créé ;
 *  3. création, puis compte rendu.
 *
 * Réservé à notre équipe : profil de l'interface standard, habilité sur l'entité racine, qui peut
 * créer au moins un type d'équipement. Le client choisi est une des entités actives : un ingénieur
 * « un client à la fois » n'importe que chez le client où il se trouve.
 *
 * Entre deux étapes, les lignes lues attendent dans un fichier du dossier temporaire de GLPI, dont
 * seule la session connaît le nom.
 */
class PluginCustombrandingAssetimport extends CommonGLPI
{
    private const SESSION_KEY = 'custombranding_assetimport';

    // ---------------------------------------------------------------------------------------
    // Accès, menu
    // ---------------------------------------------------------------------------------------

    public static function getTypeName($nb = 0)
    {
        return __('Import equipment', 'custombranding');
    }

    public static function getIcon()
    {
        return 'ti ti-file-import';
    }

    public static function canView(): bool
    {
        if (
            Session::getLoginUserID() === false
            || Session::getCurrentInterface() !== 'central'
            || PluginCustombrandingClientaccount::isClient()
        ) {
            return false;
        }
        foreach (PluginCustombrandingAssetsheet::getFamilies() as $family) {
            if ($family['itemtype']::canCreate()) {
                return true;
            }
        }
        return false;
    }

    public static function getMenuContent()
    {
        return self::canView()
            ? ['title' => self::getTypeName(), 'page' => self::getSearchURL(false), 'icon' => self::getIcon()]
            : false;
    }

    // ---------------------------------------------------------------------------------------
    // Envois
    // ---------------------------------------------------------------------------------------

    /**
     * @param array $post
     * @param array $files
     *
     * @return string adresse de la page à afficher ensuite
     */
    public static function handlePost(array $post, array $files): string
    {
        $url = PluginCustombrandingToolbox::getFrontUrl('assetimport.php');
        if (isset($post['cancel'])) {
            self::forget();
            return $url;
        }
        if (isset($post['import'])) {
            self::import(is_string($post['import']) ? $post['import'] : '');
            return $url;
        }

        // Étape 1 : le client et le contrat choisis restent dans le formulaire après une erreur.
        $entities_id  = self::toId($post['entities_id'] ?? null);
        $contracts_id = self::toId($post['contracts_id'] ?? null) ?? 0;
        try {
            self::receive($entities_id, $contracts_id, $files['file'] ?? null);
            return $url;
        } catch (RuntimeException $e) {
            Session::addMessageAfterRedirect(PluginCustombrandingToolbox::e($e->getMessage()), false, ERROR);
        }
        return PluginCustombrandingToolbox::getFrontUrl(
            'assetimport.php',
            array_filter(['entities_id' => $entities_id, 'contracts_id' => $contracts_id ?: null], 'is_int')
        );
    }

    /**
     * Lit le fichier envoyé et garde ses lignes pour l'aperçu.
     *
     * @param int|null $entities_id
     * @param int      $contracts_id
     * @param mixed    $file entrée de $_FILES
     *
     * @return void
     *
     * @throws RuntimeException message affiché à l'utilisateur
     */
    private static function receive(?int $entities_id, int $contracts_id, $file): void
    {
        self::forget();

        if ($entities_id === null || !isset(self::getEntities()[$entities_id])) {
            throw new RuntimeException(__('Choose the client.', 'custombranding'));
        }
        if ($contracts_id > 0 && !in_array($entities_id, self::getContracts()[$contracts_id]['entities'] ?? [], true)) {
            throw new RuntimeException(__('This contract is not one of this client\'s.', 'custombranding'));
        }

        $error = is_array($file) && is_int($file['error'] ?? null) ? $file['error'] : UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new RuntimeException(__('This file is not an Excel workbook (.xlsx), or it is too large.', 'custombranding'));
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name'])) {
            throw new RuntimeException(__('Choose the Excel file to import.', 'custombranding'));
        }

        $content = PluginCustombrandingAssetsheet::read((string) $file['tmp_name']);
        if ($content['rows'] === []) {
            throw new RuntimeException(trim(__('There is no equipment in this file.', 'custombranding') . ' ' . implode(' ', $content['notices'])));
        }

        $path = PluginCustombrandingAssetsheet::createTemporaryPath('json');
        $json = json_encode($content, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json) || file_put_contents($path, $json, LOCK_EX) === false) {
            throw new RuntimeException(__('The file could not be kept for the next step.', 'custombranding'));
        }
        $_SESSION[self::SESSION_KEY] = [
            'pending' => [
                'key'          => bin2hex(random_bytes(8)),
                'file'         => basename($path),
                'name'         => mb_substr(basename(str_replace('\\', '/', (string) $file['name'])), 0, 120),
                'entities_id'  => $entities_id,
                'contracts_id' => $contracts_id,
            ],
        ];
    }

    /**
     * Crée les équipements de l'aperçu. Un second clic ne crée rien : le fichier n'attend plus.
     *
     * @param string $key aperçu où l'utilisateur a cliqué. La session ne garde que le dernier fichier
     *                    envoyé : depuis l'aperçu d'un autre onglet, rien n'est créé.
     *
     * @return void
     */
    private static function import(string $key): void
    {
        $current = $_SESSION[self::SESSION_KEY]['pending']['key'] ?? $_SESSION[self::SESSION_KEY]['report']['key'] ?? null;
        if (is_string($current) && !hash_equals($current, $key)) {
            Session::addMessageAfterRedirect(
                __s('Nothing was imported: another file has been sent since this preview, probably in another tab. It is the one shown here.', 'custombranding'),
                false,
                WARNING
            );
            return;
        }

        $pending = self::getPending();
        if ($pending === null) {
            if (!isset($_SESSION[self::SESSION_KEY]['report'])) {
                Session::addMessageAfterRedirect(__s('This import has expired: send the file again.', 'custombranding'), false, WARNING);
            }
            return;
        }
        self::forget();

        // Plusieurs centaines d'équipements : le compte rendu doit exister même si le navigateur n'attend plus.
        set_time_limit(0);
        ignore_user_abort(true);

        $loader  = new PluginCustombrandingAssetloader($pending['entities_id']);
        $checked = $loader->check($pending['rows']);
        $result  = $loader->create($checked['rows'], $pending['contracts_id']);

        $created = [];
        $left    = [];
        foreach ($result['rows'] as $row) {
            if (isset($row['id'])) {
                $created[$row['family']] = ($created[$row['family']] ?? 0) + 1;
            }
            if (!isset($row['id']) || $row['notes'] !== []) {
                $left[] = $row;
            }
        }
        $_SESSION[self::SESSION_KEY] = [
            'report' => ['created' => $created, 'linked' => $result['linked'], 'rows' => $left]
                + array_intersect_key($pending, ['key' => 1, 'name' => 1, 'entities_id' => 1, 'contracts_id' => 1]),
        ];
    }

    /**
     * Fichier en attente de validation, si le client et le contrat sont toujours accessibles.
     *
     * @return array|null
     */
    private static function getPending(): ?array
    {
        $pending = $_SESSION[self::SESSION_KEY]['pending'] ?? null;
        if (!is_array($pending)) {
            return null;
        }
        $path    = GLPI_TMP_DIR . '/' . $pending['file'];
        $content = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        if (
            !is_array($content)
            || !isset(self::getEntities()[$pending['entities_id']])
            || ($pending['contracts_id'] > 0 && !isset(self::getContracts()[$pending['contracts_id']]))
        ) {
            self::forget();
            return null;
        }
        // Famille masquée du menu depuis l'envoi du fichier.
        $families        = PluginCustombrandingAssetsheet::getFamilies();
        $content['rows'] = array_values(array_filter($content['rows'], static function (array $row) use ($families): bool {
            return isset($families[$row['family']]);
        }));
        return $pending + $content;
    }

    /**
     * Oublie l'import en cours et son compte rendu.
     *
     * @return void
     */
    public static function forget(): void
    {
        $file = $_SESSION[self::SESSION_KEY]['pending']['file'] ?? null;
        if (is_string($file)) {
            @unlink(GLPI_TMP_DIR . '/' . basename($file));
        }
        unset($_SESSION[self::SESSION_KEY]);
    }

    /**
     * @param mixed $value
     *
     * @return int|null
     */
    private static function toId($value): ?int
    {
        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    // ---------------------------------------------------------------------------------------
    // Clients et contrats
    // ---------------------------------------------------------------------------------------

    /**
     * Entités actives, nommées sans l'entité racine.
     *
     * @return array<int, string>
     */
    private static function getEntities(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $entities = [];
        $active   = PluginCustombrandingClientaccount::activeEntities();
        if ($active === []) {
            return [];
        }
        foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_entities', 'WHERE' => ['id' => $active], 'ORDER' => 'completename']) as $row) {
            $path                       = explode(' > ', (string) $row['completename']);
            $entities[(int) $row['id']] = implode(' > ', count($path) > 1 ? array_slice($path, 1) : $path);
        }
        return $entities;
    }

    /**
     * Contrat en cours : même règle que le plugin formule.
     *
     * @return array critères SQL sur glpi_contracts
     */
    public static function getRunningCriteria(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        return [
            'glpi_contracts.is_deleted'  => 0,
            'glpi_contracts.is_template' => 0,
            ['OR' => [
                'glpi_contracts.renewal'    => 1,
                'glpi_contracts.begin_date' => null,
                'glpi_contracts.duration'   => 0,
                new \Glpi\DBAL\QueryExpression(
                    'DATE_ADD(' . $DB->quoteName('glpi_contracts.begin_date') . ', INTERVAL ' . $DB->quoteName('glpi_contracts.duration') . ' MONTH) >= CURDATE()'
                ),
            ]],
        ];
    }

    /**
     * Contrats en cours que l'utilisateur peut lire, et les entités actives qu'ils couvrent.
     *
     * @return array<int, array{name: string, entities: int[]}>
     */
    private static function getContracts(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $active = PluginCustombrandingClientaccount::activeEntities();
        if ($active === [] || !Contract::canView()) {
            return [];
        }

        $parents = [];
        foreach ($active as $id) {
            $parents[$id] = array_map('intval', getAncestorsOf('glpi_entities', $id));
        }

        $contracts = [];
        $contract  = new Contract();
        $request   = [
            'SELECT' => ['id', 'name', 'num', 'entities_id', 'is_recursive'],
            'FROM'   => 'glpi_contracts',
            'WHERE'  => self::getRunningCriteria() + getEntitiesRestrictCriteria('glpi_contracts', 'entities_id', $active, true),
            'ORDER'  => 'name',
        ];
        foreach ($DB->request($request) as $row) {
            $id     = (int) $row['id'];
            $owner  = (int) $row['entities_id'];
            $covers = array_values(array_filter($active, static function (int $entity) use ($row, $owner, $parents): bool {
                return $entity === $owner || ($row['is_recursive'] && in_array($owner, $parents[$entity], true));
            }));
            if ($covers !== [] && $contract->can($id, READ)) {
                $contracts[$id] = [
                    'name'     => trim((string) $row['name']) !== '' ? (string) $row['name'] : sprintf('%s %s', Contract::getTypeName(1), $row['num'] ?: $id),
                    'entities' => $covers,
                ];
            }
        }
        return $contracts;
    }

    // ---------------------------------------------------------------------------------------
    // Page
    // ---------------------------------------------------------------------------------------

    /**
     * @param array $get paramètres de l'adresse
     *
     * @return string
     */
    public static function render(array $get): string
    {
        $report  = $_SESSION[self::SESSION_KEY]['report'] ?? null;
        $pending = $report === null ? self::getPending() : null;

        if (is_array($report)) {
            $content = self::renderReport($report);
        } elseif ($pending !== null) {
            $content = self::renderPreview($pending);
        } else {
            $content = self::renderForm(self::toId($get['entities_id'] ?? null), self::toId($get['contracts_id'] ?? null) ?? 0);
        }
        return '<div class="cb-import">' . $content . '</div>';
    }

    private static function renderForm(?int $entities_id, int $contracts_id): string
    {
        $entities = self::getEntities();
        if ($entities_id === null) {
            // Déjà chez un client : il est proposé. Jamais l'entité racine sans l'avoir choisie.
            $active      = (int) ($_SESSION['glpiactive_entity'] ?? 0);
            $entities_id = $active > 0 ? $active : null;
        }

        $options = count($entities) === 1 ? '' : '<option value="">' . self::e(__('Choose the client', 'custombranding')) . '</option>';
        foreach ($entities as $id => $name) {
            $options .= '<option value="' . $id . '"' . ($id === $entities_id ? ' selected' : '') . '>' . self::e($name) . '</option>';
        }
        $contracts = '<option value="0">' . self::e(__('No contract', 'custombranding')) . '</option>';
        foreach (self::getContracts() as $id => $contract) {
            $contracts .= '<option value="' . $id . '" data-entities="' . self::e(json_encode($contract['entities'])) . '"'
                . ($id === $contracts_id ? ' selected' : '') . '>' . self::e($contract['name']) . '</option>';
        }

        return '<form method="post" enctype="multipart/form-data" class="card" action="' . self::e(PluginCustombrandingToolbox::getFrontUrl('assetimport.php')) . '" data-cb-import>'
            . '<div class="card-header"><h2 class="card-title"><i class="' . self::getIcon() . ' me-2" aria-hidden="true"></i>' . self::e(self::getTypeName()) . '</h2></div>'
            . '<div class="card-body">'
            . self::renderStep(
                1,
                __('Fill in the template', 'custombranding'),
                '<p>' . self::e(__('One tab per kind of equipment, one piece of equipment per line. You or the client can fill it in.', 'custombranding')) . '</p>'
                . '<a class="btn btn-outline-secondary" href="' . self::e(PluginCustombrandingToolbox::getFrontUrl('assetimport.php', ['template' => 1])) . '">'
                . '<i class="ti ti-download me-1" aria-hidden="true"></i>' . self::e(__('Download the Excel template', 'custombranding')) . '</a>'
            )
            . self::renderStep(
                2,
                __('Choose the client', 'custombranding'),
                '<div class="cb-import__fields">'
                . '<div><label class="form-label" for="cb-import-entity">' . self::e(__('Client', 'custombranding')) . '</label>'
                . '<select class="form-select" id="cb-import-entity" name="entities_id" required>' . $options . '</select></div>'
                . '<div><label class="form-label" for="cb-import-contract">' . self::e(Contract::getTypeName(1)) . '</label>'
                . '<select class="form-select" id="cb-import-contract" name="contracts_id">' . $contracts . '</select>'
                . '<small class="form-hint">' . self::e(__('The imported equipment will be attached to it.', 'custombranding')) . '</small></div></div>'
            )
            . self::renderStep(
                3,
                __('Send the file', 'custombranding'),
                '<input type="file" class="form-control" name="file" required accept=".xlsx" aria-label="' . self::e(__('Excel file (.xlsx)', 'custombranding')) . '">'
                . '<small class="form-hint">' . self::e(__('Nothing is created yet: the next page shows what will be imported.', 'custombranding')) . '</small>'
            )
            . '</div><div class="card-footer text-end">'
            . '<button type="submit" class="btn btn-primary" name="check" value="1" data-cb-wait="' . self::e(__('Checking…', 'custombranding')) . '">'
            . self::e(__('Check the file', 'custombranding')) . '</button>'
            . '</div>' . Html::closeForm(false);
    }

    private static function renderStep(int $number, string $title, string $content): string
    {
        return '<section class="cb-import__step"><span class="cb-import__number" aria-hidden="true">' . $number . '</span>'
            . '<div><h3>' . self::e($title) . '</h3>' . $content . '</div></section>';
    }

    private static function renderPreview(array $pending): string
    {
        $checked = (new PluginCustombrandingAssetloader($pending['entities_id']))->check($pending['rows']);
        $counts  = array_count_values(array_column($checked['rows'], 'status'));
        $new     = $counts[PluginCustombrandingAssetloader::NEW_ROW] ?? 0;

        $ready = [];
        $watch = [];
        foreach ($checked['rows'] as $row) {
            if ($row['status'] === PluginCustombrandingAssetloader::NEW_ROW && $row['notes'] === []) {
                $ready[] = $row;
            } else {
                $watch[] = $row;
            }
        }

        $html = self::renderHead(__('Before importing', 'custombranding'), $pending)
            . '<div class="card-body">' . self::renderCounts([
                [$new, __('to create', 'custombranding'), 'new'],
                [$counts[PluginCustombrandingAssetloader::KNOWN] ?? 0, __('already there', 'custombranding'), 'known'],
                [$counts[PluginCustombrandingAssetloader::ERROR] ?? 0, __('in error', 'custombranding'), 'error'],
            ]);

        if ($pending['notices'] !== []) {
            $html .= '<div class="alert alert-warning"><ul class="mb-0">';
            foreach ($pending['notices'] as $notice) {
                $html .= '<li>' . self::e($notice) . '</li>';
            }
            $html .= '</ul></div>';
        }
        if ($checked['created'] !== []) {
            $html .= '<h3>' . self::e(__('New values, added to the lists', 'custombranding')) . '</h3><dl class="cb-import__values">';
            foreach ($checked['created'] as $label => $values) {
                $html .= '<dt>' . self::e($label) . '</dt><dd>' . self::e(implode(', ', $values)) . '</dd>';
            }
            $html .= '</dl>';
        }
        if ($watch !== []) {
            $html .= '<h3>' . self::e(__('Lines to check', 'custombranding')) . '</h3>' . self::renderRows($watch);
        }
        if ($ready !== []) {
            $html .= '<details class="cb-import__all"' . ($watch === [] ? ' open' : '') . '><summary>'
                . self::e(sprintf(_n('%d line without remark', '%d lines without remark', count($ready), 'custombranding'), count($ready)))
                . '</summary>' . self::renderRows($ready) . '</details>';
        }

        return $html . '</div><form method="post" class="card-footer cb-import__actions" action="' . self::e(PluginCustombrandingToolbox::getFrontUrl('assetimport.php')) . '" data-cb-import>'
            . '<button type="submit" class="btn btn-ghost-secondary" name="cancel" value="1">' . self::e(__('Choose another file', 'custombranding')) . '</button>'
            . '<button type="submit" class="btn btn-primary" name="import" value="' . self::e($pending['key'] ?? '1') . '"' . ($new === 0 ? ' disabled' : '')
            . ' data-cb-wait="' . self::e(__('Importing…', 'custombranding')) . '">'
            . self::e(sprintf(_n('Import %d piece of equipment', 'Import %d pieces of equipment', $new, 'custombranding'), $new)) . '</button>'
            . Html::closeForm(false) . '</div>';
    }

    private static function renderReport(array $report): string
    {
        $families = PluginCustombrandingAssetsheet::getFamilies();
        $total    = array_sum($report['created']);

        $html = self::renderHead(
            $total === 0
                ? __('Nothing was imported', 'custombranding')
                : sprintf(_n('%d piece of equipment imported', '%d pieces of equipment imported', $total, 'custombranding'), $total),
            $report
        ) . '<div class="card-body">';

        if ($total > 0) {
            $html .= '<ul class="cb-import__done">';
            foreach ($report['created'] as $family => $count) {
                if (!isset($families[$family])) {
                    continue;
                }
                $url = $families[$family]['itemtype']::getSearchURL() . '?' . http_build_query([
                    'reset'    => 'reset',
                    'criteria' => [['field' => 80, 'searchtype' => 'equals', 'value' => $report['entities_id']]],
                ]);
                $html .= '<li><a href="' . self::e($url) . '"><strong>' . (int) $count . '</strong> ' . self::e($families[$family]['label']) . '</a></li>';
            }
            $html .= '</ul>';
            if ($report['contracts_id'] > 0) {
                $html .= '<p>' . self::e(sprintf(_n('%d attached to the contract.', '%d attached to the contract.', $report['linked'], 'custombranding'), $report['linked'])) . '</p>';
            }
        }
        if ($report['rows'] !== []) {
            $html .= '<h3>' . self::e(__('Lines to check', 'custombranding')) . '</h3>'
                . '<p>' . self::e(__('Correct them in the file, then import it again: what is already there is not created twice.', 'custombranding')) . '</p>'
                . self::renderRows($report['rows']);
        }

        return $html . '</div><div class="card-footer text-end"><a class="btn btn-primary" href="'
            . self::e(PluginCustombrandingToolbox::getFrontUrl('assetimport.php', ['new' => 1])) . '">'
            . self::e(__('Import another file', 'custombranding')) . '</a></div></div>';
    }

    /** Début d'une carte : titre, puis fichier, client et contrat. */
    private static function renderHead(string $title, array $import): string
    {
        $details = [$import['name'], self::getEntities()[$import['entities_id']] ?? ''];
        if ($import['contracts_id'] > 0) {
            $details[] = self::getContracts()[$import['contracts_id']]['name'] ?? '';
        }
        $icons = ['ti-file-spreadsheet', 'ti-building', 'ti-file-text'];
        $html  = '<div class="card"><div class="card-header cb-import__head"><h2 class="card-title">' . self::e($title) . '</h2><p>';
        foreach ($details as $index => $detail) {
            if ($detail !== '') {
                $html .= '<span><i class="ti ' . $icons[$index] . '" aria-hidden="true"></i> ' . self::e($detail) . '</span>';
            }
        }
        return $html . '</p></div>';
    }

    /**
     * @param array<int, array{0: int, 1: string, 2: string}> $counts nombre, texte, variante
     *
     * @return string
     */
    private static function renderCounts(array $counts): string
    {
        $html = '<ul class="cb-import__counts">';
        foreach ($counts as [$count, $label, $variant]) {
            $html .= '<li class="cb-import__count' . ($count > 0 ? ' cb-import__count--' . $variant : '') . '"><strong>' . $count . '</strong> ' . self::e($label) . '</li>';
        }
        return $html . '</ul>';
    }

    private static function renderRows(array $rows): string
    {
        $families = PluginCustombrandingAssetsheet::getFamilies();
        $columns  = PluginCustombrandingAssetsheet::getColumns();
        $shown    = ['name', 'serial', 'type', 'manufacturer', 'model', 'location', 'state', 'user'];
        $marks    = [
            PluginCustombrandingAssetloader::NEW_ROW => ['new', __('To create', 'custombranding')],
            PluginCustombrandingAssetloader::KNOWN   => ['known', __('Ignored', 'custombranding')],
            PluginCustombrandingAssetloader::ERROR   => ['error', __('Error', 'custombranding')],
        ];

        // Une colonne vide partout n'apprend rien.
        $shown = array_filter($shown, static function (string $column) use ($rows): bool {
            return $column === 'name' || implode('', array_column(array_column($rows, 'values'), $column)) !== '';
        });
        $with_notes = array_filter(array_column($rows, 'notes')) !== [];

        $html = '<div class="table-responsive"><table class="table table-sm cb-import__table"><thead><tr>'
            . '<th scope="col">' . self::e(__('Line', 'custombranding')) . '</th>';
        if ($with_notes) {
            $html .= '<th scope="col">' . self::e(__('Result', 'custombranding')) . '</th>';
        }
        foreach ($shown as $column) {
            $html .= '<th scope="col">' . self::e($columns[$column]) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        foreach ($rows as $row) {
            [$variant, $label] = isset($row['id']) ? ['new', __('Created', 'custombranding')] : $marks[$row['status']];
            $html .= '<tr><td class="cb-import__line">' . self::e(($families[$row['family']]['label'] ?? '') . ', ' . $row['line']) . '</td>';
            if ($with_notes) {
                $html .= '<td class="cb-import__result"><span class="cb-import__mark cb-import__mark--' . $variant . '">' . self::e($label) . '</span> '
                    . self::e(implode(' ', $row['notes'])) . '</td>';
            }
            foreach ($shown as $column) {
                $html .= '<td>' . self::e(mb_strimwidth($row['values'][$column], 0, 80, '…')) . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table></div>';
    }

    /**
     * @param mixed $value
     *
     * @return string
     */
    private static function e($value): string
    {
        return PluginCustombrandingToolbox::e($value);
    }
}
