<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use CommonDBTM;
use CommonGLPI;
use Contract;
use Entity;
use Html;
use Session;

/**
 * Paramètres « Rapports » d'une entité (onglet sur l'entité).
 *
 * Organisation retenue dans GLPI :
 *  - l'ESN est l'entité qui porte le contrat ;
 *  - un client final est une sous-entité de l'ESN ;
 *  - en vente directe (case cochée sur l'entité du contrat), l'entité du contrat
 *    est le client final et il n'y a pas d'ESN : les rapports portent alors la
 *    marque et le code de l'entité racine (Aptitude).
 *
 * Le code sert aux références (RPT-CUR-<ESN>-<client final ou GEN>-…), le logo,
 * la couleur et le nom à la marque blanche des documents.
 */
class EntityConfig extends CommonDBTM
{
    public static string $rightname = 'entity';

    /** Charte des rapports : orange institutionnel (C0 M59 J88 N0) et brun associé (C25 M71 J100 N15). */
    public const DEFAULT_COLOR = '#f58436';
    public const ACCENT_COLOR  = '#a85a25';
    /** Ancienne couleur par défaut, encore présente dans les rapports figés avant la charte. */
    public const LEGACY_COLOR  = '#1f3864';
    public const DEFAULT_BRAND = 'Aptitude';
    public const DEFAULT_CODE  = 'APT';

    private const LOGO_MAX_BYTES = 512000;

    public static function getTypeName($nb = 0)
    {
        return __('Paramètres des rapports', 'rapport');
    }

    // ------------------------------------------------------------------
    // Lecture
    // ------------------------------------------------------------------

    /**
     * Paramètres d'une entité (valeurs vides si non renseignés).
     *
     * @return array{code: string, is_direct_sale: int, brand_name: string, color: string, logo: string, emails: string}
     */
    public static function getFor(int $entities_id): array
    {
        static $cache = [];
        if (!isset($cache[$entities_id])) {
            $config = new self();
            $row    = $config->getFromDBByCrit(['entities_id' => $entities_id]) ? $config->fields : [];
            $cache[$entities_id] = [
                'code'           => (string) ($row['code'] ?? ''),
                'is_direct_sale' => (int) ($row['is_direct_sale'] ?? 0),
                'brand_name'     => (string) ($row['brand_name'] ?? ''),
                'color'          => (string) ($row['color'] ?? ''),
                'logo'           => (string) ($row['logo'] ?? ''),
                'emails'         => (string) ($row['emails'] ?? ''),
            ];
        }
        return $cache[$entities_id];
    }

    /** Code de l'entité pour les références (dérivé du nom s'il n'est pas renseigné). */
    public static function code(int $entities_id): string
    {
        $code = strtoupper(trim(self::getFor($entities_id)['code']));
        if ($code !== '') {
            return $code;
        }
        if ($entities_id === 0) {
            return self::DEFAULT_CODE;
        }
        $name = self::entityName($entities_id);
        $name = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)));
        return $name !== '' ? substr($name, 0, 4) : 'E' . $entities_id;
    }

    public static function isDirectSale(int $entities_id): bool
    {
        return self::getFor($entities_id)['is_direct_sale'] === 1;
    }

    /** Nom de l'entité seul (« Client Test »), sans son chemin (« Root entity > ESN Test > »). */
    public static function entityName(int $entities_id): string
    {
        static $names = [];
        if ($entities_id < 0) {
            return '';
        }
        if (!array_key_exists($entities_id, $names)) {
            $entity              = new Entity();
            $names[$entities_id] = $entity->getFromDB($entities_id) ? (string) $entity->fields['name'] : '';
        }
        return $names[$entities_id];
    }

    /** Nom seul à partir d'un nom complet figé dans un rapport validé avant ce changement. */
    public static function shortName(string $name): string
    {
        $pos = strrpos($name, ' > ');
        return $pos === false ? $name : substr($name, $pos + 3);
    }

    /** Adresses supplémentaires à prévenir lors de l'envoi au client. @return list<string> */
    public static function emails(int $entities_id): array
    {
        $emails = preg_split('/[\s,;]+/', self::getFor($entities_id)['emails']) ?: [];
        return array_values(array_filter($emails, static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
    }

    /**
     * Parties d'un rapport à partir du contrat et du client final choisi.
     *
     * @return array{esn: int, client: int, entities_id: int, is_recursive: int}
     *   esn = entité ESN (-1 en vente directe), client = client final (0 = aucun / général).
     *   entities_id / is_recursive : entité du rapport, qui fixe sa visibilité dans GLPI
     *   (un rapport sans client final est visible de toutes les sous-entités de l'ESN).
     */
    public static function resolveParties(Contract $contract, int $client_entity): array
    {
        $contract_entity = (int) $contract->fields['entities_id'];

        if (self::isDirectSale($contract_entity)) {
            return ['esn' => -1, 'client' => $contract_entity, 'entities_id' => $contract_entity, 'is_recursive' => 0];
        }
        if ($client_entity > 0 && $client_entity !== $contract_entity && in_array($client_entity, self::clientEntities($contract), true)) {
            return ['esn' => $contract_entity, 'client' => $client_entity, 'entities_id' => $client_entity, 'is_recursive' => 0];
        }
        return ['esn' => $contract_entity, 'client' => 0, 'entities_id' => $contract_entity, 'is_recursive' => 1];
    }

    /**
     * Clients finals possibles d'un contrat : sous-entités de l'entité du contrat
     * (le contrat doit être récursif pour être visible depuis ces sous-entités).
     *
     * @return list<int>
     */
    public static function clientEntities(Contract $contract): array
    {
        $entity = (int) $contract->fields['entities_id'];
        if (self::isDirectSale($entity)) {
            return [];
        }
        $sons = array_map('intval', array_values(getSonsOf('glpi_entities', $entity)));
        return array_values(array_filter($sons, static fn($id) => $id !== $entity));
    }

    /**
     * Marque blanche d'un rapport : l'ESN si elle a un nom, un logo ou une couleur ;
     * sinon (et en vente directe) l'entité racine.
     *
     * @return array{name: string, color: string, logo: string}
     */
    public static function branding(int $esn): array
    {
        $root = self::getFor(0);
        $esn_config = $esn >= 0 ? self::getFor($esn) : null;

        $name  = $esn_config && $esn > 0 ? ($esn_config['brand_name'] ?: self::entityName($esn)) : ($root['brand_name'] ?: self::DEFAULT_BRAND);
        $color = ($esn_config['color'] ?? '') ?: ($root['color'] ?: self::DEFAULT_COLOR);
        $logo  = ($esn_config['logo'] ?? '') ?: $root['logo'];

        return [
            'name'  => $name,
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $color) ? $color : self::DEFAULT_COLOR,
            'logo'  => str_starts_with($logo, 'data:image/') ? $logo : '',
        ];
    }

    // ------------------------------------------------------------------
    // Onglet sur l'entité
    // ------------------------------------------------------------------

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Entity && Report::canView() && Session::haveRight('entity', READ)) {
            return self::createTabEntry(Report::getTypeName(2), 0, $item::class, Report::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!($item instanceof Entity)) {
            return false;
        }
        $entities_id = (int) $item->getID();
        $config      = self::getFor($entities_id);
        $canedit     = self::canEditEntity($entities_id);
        $disabled    = $canedit ? '' : ' disabled';
        $code        = self::code($entities_id);

        echo '<div class="p-3">';
        echo '<form method="post" enctype="multipart/form-data" action="' . htmlescape(self::getFormURL()) . '">';
        echo '<input type="hidden" name="entities_id" value="' . $entities_id . '">';
        echo '<div class="row">';

        echo '<div class="col-md-4 mb-3"><label class="form-label" for="rapport_code">' . htmlescape(__('Code pour les références', 'rapport')) . '</label>'
            . '<input class="form-control" id="rapport_code" name="code" maxlength="20" pattern="[A-Za-z0-9]{1,20}" value="' . htmlescape($config['code']) . '" placeholder="' . htmlescape($code) . '"' . $disabled . '>'
            . '<div class="form-text">' . htmlescape(sprintf(__('Code utilisé : %s (ex. RPT-CUR-%s-…).', 'rapport'), $code, $code)) . '</div></div>';

        echo '<div class="col-md-4 mb-3"><div class="form-label">' . htmlescape(__('Vente directe', 'rapport')) . '</div>'
            . '<label class="form-check form-switch"><input class="form-check-input" type="checkbox" name="is_direct_sale" value="1"'
            . ($config['is_direct_sale'] ? ' checked' : '') . $disabled . '><span class="form-check-label">'
            . htmlescape(__('Cette entité est un client final sans ESN (contrats signés en direct)', 'rapport')) . '</span></label></div>';

        echo '<div class="col-md-4 mb-3"><label class="form-label" for="rapport_brand">' . htmlescape(__('Nom affiché sur les documents', 'rapport')) . '</label>'
            . '<input class="form-control" id="rapport_brand" name="brand_name" maxlength="255" value="' . htmlescape($config['brand_name']) . '" placeholder="' . htmlescape(self::entityName($entities_id)) . '"' . $disabled . '></div>';

        echo '<div class="col-md-4 mb-3"><label class="form-label" for="rapport_color">' . htmlescape(__('Couleur principale', 'rapport')) . '</label>'
            . '<input class="form-control form-control-color" type="color" id="rapport_color" name="color" value="' . htmlescape($config['color'] ?: self::DEFAULT_COLOR) . '"' . $disabled . '></div>';

        echo '<div class="col-md-4 mb-3"><label class="form-label" for="rapport_logo">' . htmlescape(__('Logo (PNG, JPEG ou WebP, 500 Ko max.)', 'rapport')) . '</label>';
        if ($config['logo'] !== '') {
            echo '<div class="mb-2"><img src="' . htmlescape($config['logo']) . '" alt="" style="max-height:48px;max-width:200px"></div>';
            if ($canedit) {
                echo '<label class="form-check"><input class="form-check-input" type="checkbox" name="_remove_logo" value="1"><span class="form-check-label">'
                    . htmlescape(__('Supprimer le logo', 'rapport')) . '</span></label>';
            }
        }
        if ($canedit) {
            echo '<input class="form-control" type="file" id="rapport_logo" name="logo" accept="image/png,image/jpeg,image/webp">';
        }
        echo '</div>';

        echo '<div class="col-md-4 mb-3"><label class="form-label" for="rapport_emails">' . htmlescape(__('Adresses à prévenir lors de l\'envoi d\'un rapport', 'rapport')) . '</label>'
            . '<textarea class="form-control" id="rapport_emails" name="emails" rows="3"' . $disabled . '>' . htmlescape($config['emails']) . '</textarea>'
            . '<div class="form-text">' . htmlescape(__('En plus des utilisateurs ayant le droit « Confirmer la réception » sur cette entité.', 'rapport')) . '</div></div>';

        echo '</div>';
        if ($canedit) {
            echo '<button type="submit" name="update" value="1" class="btn btn-primary"><i class="ti ti-device-floppy me-1"></i>'
                . htmlescape(_x('button', 'Save')) . '</button>';
        }
        Html::closeForm();
        echo '</div>';

        return true;
    }

    public static function canEditEntity(int $entities_id): bool
    {
        return Session::haveRight('entity', UPDATE)
            && Session::haveAccessToEntity($entities_id)
            && (Session::haveRight(Report::$rightname, Report::VALIDATE) || Session::haveRight(Report::$rightname, UPDATE));
    }

    /**
     * Enregistrement du formulaire de l'onglet.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     */
    public static function saveFromForm(array $post, array $files): bool
    {
        $entities_id = (int) ($post['entities_id'] ?? -1);
        if ($entities_id < 0 || !self::canEditEntity($entities_id)) {
            return false;
        }

        $code  = strtoupper(trim((string) ($post['code'] ?? '')));
        $color = (string) ($post['color'] ?? '');
        $input = [
            'entities_id'    => $entities_id,
            'code'           => preg_match('/^[A-Z0-9]{1,20}$/', $code) ? $code : '',
            'is_direct_sale' => empty($post['is_direct_sale']) ? 0 : 1,
            'brand_name'     => mb_substr(trim((string) ($post['brand_name'] ?? '')), 0, 255),
            'color'          => preg_match('/^#[0-9a-fA-F]{6}$/', $color) && strtolower($color) !== self::DEFAULT_COLOR ? $color : '',
            'emails'         => implode("\n", array_filter(
                preg_split('/[\s,;]+/', (string) ($post['emails'] ?? '')) ?: [],
                static fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false
            )),
        ];

        if (!empty($post['_remove_logo'])) {
            $input['logo'] = '';
        }
        $upload = $files['logo'] ?? null;
        $error  = is_array($upload) ? (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_NO_FILE) {
            $received = $error === UPLOAD_ERR_OK && is_uploaded_file((string) $upload['tmp_name']);
            $mime     = $received ? (string) (new \finfo(FILEINFO_MIME_TYPE))->file((string) $upload['tmp_name']) : '';
            $size     = $received ? (int) filesize((string) $upload['tmp_name']) : 0;
            if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true) || $size > self::LOGO_MAX_BYTES) {
                Session::addMessageAfterRedirect(__('Logo refusé : PNG, JPEG ou WebP de 500 Ko au plus.', 'rapport'), false, ERROR);
            } else {
                $input['logo'] = 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents((string) $upload['tmp_name']));
            }
        }

        $config = new self();
        if ($config->getFromDBByCrit(['entities_id' => $entities_id])) {
            return $config->update(['id' => $config->getID()] + $input);
        }
        return (bool) $config->add($input);
    }

    public function prepareInputForAdd($input)
    {
        return $this->checkUniqueCode($input);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->checkUniqueCode($input);
    }

    /**
     * Deux entités ne peuvent pas partager un code : les références seraient ambiguës.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|false
     */
    private function checkUniqueCode(array $input): array|false
    {
        if (($input['code'] ?? '') === '') {
            return $input;
        }
        $where = ['code' => $input['code']];
        if (!$this->isNewItem()) {
            $where[] = ['NOT' => ['id' => $this->getID()]];
        }
        if (countElementsInTable(self::getTable(), $where) > 0) {
            Session::addMessageAfterRedirect(
                htmlescape(sprintf(__('Le code %s est déjà utilisé par une autre entité.', 'rapport'), $input['code'])),
                false,
                ERROR
            );
            return false;
        }
        return $input;
    }
}
