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
 * Logos par entité : onglet « Logo » de la fiche d'une entité et choix du logo affiché.
 *
 * Une entité peut déposer son logo principal et son logo réduit. Le logo affiché est celui
 * de l'entité active ou, à défaut, celui de l'entité parente la plus proche qui en a un ;
 * sans aucun logo d'entité, c'est le logo général de la configuration du plugin.
 * Les deux logos viennent toujours de la même entité (pas de logo réduit d'un parent à côté
 * du logo principal d'un enfant) ; il manque l'un des deux : l'autre le remplace.
 *
 * Les fichiers sont stockés sous GLPI_PLUGIN_DOC_DIR/custombranding/entities/<id>/
 * (voir PluginCustombrandingImage) et servis par front/asset.php?entity=<id> aux seuls
 * utilisateurs connectés qui ont accès à l'entité demandée.
 *
 * La page de connexion garde le logo général : avant la connexion, l'entité n'est pas connue.
 */
class PluginCustombrandingEntitylogo extends CommonGLPI
{
    /**
     * @param int $nb
     *
     * @return string
     */
    public static function getTypeName($nb = 0)
    {
        return __('Logo', 'custombranding');
    }

    /**
     * Icône de l'onglet (GLPI 11 et 12).
     *
     * @return string
     */
    public static function getIcon()
    {
        return 'ti ti-photo';
    }

    // ---------------------------------------------------------------------------------------
    // Choix du logo
    // ---------------------------------------------------------------------------------------

    /**
     * Entité dont les logos s'appliquent à $entities_id : elle-même si elle a un logo,
     * sinon l'entité parente la plus proche qui en a un ; null si aucune n'en a.
     *
     * @param int $entities_id
     *
     * @return int|null
     */
    public static function getOwner(int $entities_id): ?int
    {
        /** @var array<int, int|null> $cache */
        static $cache = [];

        $with_images = PluginCustombrandingImage::getEntitiesWithImages();
        if ($entities_id < 0 || count($with_images) === 0) {
            return null;
        }
        if (in_array($entities_id, $with_images, true)) {
            return $entities_id;
        }
        if (array_key_exists($entities_id, $cache)) {
            return $cache[$entities_id];
        }

        $ancestors  = array_map('intval', array_values((new DbUtils())->getAncestorsOf('glpi_entities', $entities_id)));
        $candidates = array_values(array_intersect($ancestors, $with_images));

        $owner = null;
        if (count($candidates) === 1) {
            $owner = $candidates[0];
        } elseif (count($candidates) > 1) {
            // Plusieurs parents ont un logo : le plus proche (niveau le plus profond) l'emporte.
            /** @var \DBmysql $DB */
            global $DB;
            $level = -1;
            foreach (
                $DB->request([
                    'SELECT' => ['id', 'level'],
                    'FROM'   => 'glpi_entities',
                    'WHERE'  => ['id' => $candidates],
                ]) as $row
            ) {
                if ((int) $row['level'] > $level) {
                    $level = (int) $row['level'];
                    $owner = (int) $row['id'];
                }
            }
        }

        return $cache[$entities_id] = $owner;
    }

    /**
     * Logos qui s'appliquent à une entité : entité qui les fournit et fichier utilisé
     * pour chaque logo (le logo principal remplace le réduit absent, et inversement).
     *
     * @param int $entities_id
     *
     * @return array{owner: int, logo_main: string, logo_reduced: string}|null
     */
    public static function resolve(int $entities_id): ?array
    {
        $owner = self::getOwner($entities_id);
        if ($owner === null) {
            return null;
        }
        $has_main    = PluginCustombrandingImage::getStoredPath('logo_main', $owner) !== null;
        $has_reduced = PluginCustombrandingImage::getStoredPath('logo_reduced', $owner) !== null;

        return [
            'owner'        => $owner,
            'logo_main'    => $has_main ? 'logo_main' : 'logo_reduced',
            'logo_reduced' => $has_reduced ? 'logo_reduced' : 'logo_main',
        ];
    }

    /**
     * URL d'un logo (« logo_main » ou « logo_reduced ») tel qu'il s'affiche pour une entité,
     * ou null si aucun logo d'entité ne s'applique (le logo général est alors utilisé).
     *
     * @param string $slot
     * @param int    $entities_id
     *
     * @return string|null
     */
    public static function getImageUrl(string $slot, int $entities_id): ?string
    {
        $resolved = self::resolve($entities_id);
        if ($resolved === null || !PluginCustombrandingImage::isValidEntitySlot($slot)) {
            return null;
        }
        $file_slot = $resolved[$slot];
        $info      = PluginCustombrandingImage::getInfo($file_slot, $resolved['owner']);
        if ($info === null) {
            return null;
        }
        return PluginCustombrandingToolbox::getFrontUrl('asset.php', [
            'slot'   => $file_slot,
            'entity' => $entities_id,
            'v'      => $info['version'],
        ]);
    }

    /**
     * Entité active de l'utilisateur connecté, null sur une page anonyme.
     *
     * @return int|null
     */
    public static function getActiveEntity(): ?int
    {
        if (Session::getLoginUserID() === false || !isset($_SESSION['glpiactive_entity'])) {
            return null;
        }
        return (int) $_SESSION['glpiactive_entity'];
    }

    /**
     * front/asset.php?slot=…&entity=… : envoie le logo qui s'applique à l'entité demandée,
     * à condition que l'utilisateur soit connecté et ait accès à cette entité.
     * Le logo d'une entité parente est ainsi servi sans donner accès à cette entité.
     *
     * @param string $slot              Emplacement demandé (non fiable : vient de l'URL)
     * @param string $requested_version Paramètre « v » de l'URL
     * @param string $entity            Paramètre « entity » de l'URL (non fiable)
     *
     * @return void
     */
    public static function serve(string $slot, string $requested_version, string $entity): void
    {
        $entities_id = ctype_digit($entity) && strlen($entity) <= 10 ? (int) $entity : -1;
        $owner       = $entities_id >= 0
            && PluginCustombrandingImage::isValidEntitySlot($slot)
            && Session::getLoginUserID() !== false
            && (Session::haveAccessToEntity($entities_id) || self::isOnChoicePage($entities_id))
            ? self::getOwner($entities_id)
            : null;

        if ($owner === null) {
            PluginCustombrandingImage::sendNotFound();
            return;
        }
        PluginCustombrandingImage::serve($slot, $requested_version, $owner);
    }

    /**
     * Page de choix d'« Un client à la fois » : logos de tous les clients de l'utilisateur et de sa
     * propre entité, même quand il est déjà chez l'un d'eux.
     *
     * @param int $entities_id
     *
     * @return bool
     */
    private static function isOnChoicePage(int $entities_id): bool
    {
        return PluginCustombrandingClientspace::isActive()
            && ($entities_id === self::getHomeEntity() || isset(PluginCustombrandingClientlist::getAll()[$entities_id]));
    }

    /**
     * Logo principal de l'entité de l'utilisateur, quelle que soit l'entité active.
     *
     * @return string|null null sans logo d'entité ni logo général
     */
    public static function getHomeLogoUrl(): ?string
    {
        $home = self::getHomeEntity();
        return ($home === null ? null : self::getImageUrl('logo_main', $home))
            ?? PluginCustombrandingConfig::getImageUrl('logo_main')
            ?? PluginCustombrandingConfig::getImageUrl('logo_reduced');
    }

    /**
     * Entité de l'utilisateur : la plus haute de celles où son profil est habilité.
     *
     * @return int|null
     */
    private static function getHomeEntity(): ?int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = array_map('intval', array_column($_SESSION['glpiactiveprofile']['entities'] ?? [], 'id'));
        if (count($ids) < 2) {
            return $ids === [] ? null : (int) reset($ids);
        }
        $rows = $DB->request([
            'SELECT' => 'id',
            'FROM'   => 'glpi_entities',
            'WHERE'  => ['id' => $ids],
            'ORDER'  => ['level', 'id'],
            'LIMIT'  => 1,
        ]);
        foreach ($rows as $row) {
            return (int) $row['id'];
        }
        return null;
    }

    // ---------------------------------------------------------------------------------------
    // Onglet de la fiche entité
    // ---------------------------------------------------------------------------------------

    /**
     * L'utilisateur peut-il changer les logos de cette entité ?
     * Même règle que la fiche entité : droit de modifier les entités et accès à celle-ci
     * (l'administrateur d'un client gère son entité et ses sous-entités, pas les autres).
     *
     * @param int $entities_id
     *
     * @return bool
     */
    public static function canEditEntity(int $entities_id): bool
    {
        return $entities_id >= 0
            && Session::haveRight('entity', UPDATE)
            && Session::haveAccessToEntity($entities_id);
    }

    /**
     * @param CommonGLPI $item
     * @param int        $withtemplate
     *
     * @return string
     */
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!($item instanceof Entity) || $item->isNewItem() || !Session::haveRight('entity', READ)) {
            return '';
        }
        return self::createTabEntry(self::getTypeName(), 0, Entity::class, self::getIcon());
    }

    /**
     * @param CommonGLPI $item
     * @param int        $tabnum
     * @param int        $withtemplate
     *
     * @return bool
     */
    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!($item instanceof Entity)) {
            return false;
        }
        self::showForEntity((int) $item->getID());
        return true;
    }

    /**
     * Contenu de l'onglet : un aperçu par logo, l'envoi d'un fichier et sa suppression.
     *
     * @param int $entities_id
     *
     * @return void
     */
    private static function showForEntity(int $entities_id): void
    {
        $canedit = self::canEditEntity($entities_id);
        $slots   = array_intersect_key(
            PluginCustombrandingImage::getSlots(),
            array_flip(PluginCustombrandingImage::ENTITY_SLOTS)
        );

        echo '<div class="custombranding-entitylogo p-3">';
        if ($canedit) {
            echo '<form method="post" enctype="multipart/form-data" action="'
                . PluginCustombrandingToolbox::e(PluginCustombrandingToolbox::getFrontUrl('entitylogo.form.php')) . '">';
            echo '<input type="hidden" name="entities_id" value="' . $entities_id . '">';
        }

        foreach ($slots as $slot => $meta) {
            self::showSlot($entities_id, $slot, $meta, $canedit);
        }

        if ($canedit) {
            echo '<div class="pt-3">';
            echo '<button type="submit" name="update" value="1" class="btn btn-primary">'
                . '<i class="ti ti-device-floppy me-1"></i>' . PluginCustombrandingToolbox::e(_sx('button', 'Save'))
                . '</button>';
            echo '</div>';
            // Html::closeForm() ajoute le jeton CSRF « _glpi_csrf_token » en GLPI 10/11 ;
            // GLPI 12 contrôle les en-têtes Sec-Fetch-Site / Origin.
            Html::closeForm();
        }
        echo '</div>';
    }

    /**
     * Ligne d'un logo : libellé, aperçu de ce qui s'affiche, champ d'envoi.
     *
     * @param int    $entities_id
     * @param string $slot
     * @param array  $meta        Emplacement (PluginCustombrandingImage::getSlots())
     * @param bool   $canedit
     *
     * @return void
     */
    private static function showSlot(int $entities_id, string $slot, array $meta, bool $canedit): void
    {
        $own = PluginCustombrandingImage::getInfo($slot, $entities_id);
        $id  = 'custombranding_entity_' . $slot;

        // Ce qui s'affiche pour l'entité : son propre fichier, celui d'un parent ou le logo général.
        $resolved = self::resolve($entities_id);
        if ($resolved !== null) {
            $url = self::getImageUrl($slot, $entities_id);
            if ($own !== null) {
                $details    = [strtoupper($own['extension']), Toolbox::getSize($own['size'])];
                $dimensions = PluginCustombrandingImage::getDimensions($slot, $entities_id);
                if ($dimensions !== null) {
                    $details[] = $dimensions[0] . ' × ' . $dimensions[1] . ' px';
                }
                $origin = implode(' · ', $details);
            } elseif ($resolved['owner'] === $entities_id) {
                $origin = $slot === 'logo_reduced'
                    ? __('Main logo used', 'custombranding')
                    : __('Reduced logo used', 'custombranding');
            } else {
                $origin = sprintf(__('Inherited from %s', 'custombranding'), self::getEntityName($resolved['owner']));
            }
        } else {
            $url = PluginCustombrandingConfig::getImageUrl($slot);
            if ($url === null && $slot === 'logo_reduced') {
                $url = PluginCustombrandingConfig::getImageUrl('logo_main');
            }
            $origin = $url !== null ? __('General logo', 'custombranding') : '';
        }

        echo '<div class="row g-3 align-items-center py-3 border-bottom">';

        echo '<div class="col-12 col-lg-3">';
        echo '<label class="form-label fw-bold mb-1" for="' . PluginCustombrandingToolbox::e($id) . '">'
            . PluginCustombrandingToolbox::e($meta['label']) . '</label>';
        echo '<div class="small text-muted">' . PluginCustombrandingToolbox::e($meta['help']) . '</div>';
        echo '</div>';

        echo '<div class="col-12 col-md-5 col-lg-4">';
        if ($url !== null) {
            // Aperçu sur la couleur du menu ; un logo hérité est un peu estompé.
            echo '<div class="rounded border p-2 text-center" style="background: var(--glpi-mainmenu-bg, #2f3f64);">';
            echo '<img src="' . PluginCustombrandingToolbox::e($url) . '" alt="' . PluginCustombrandingToolbox::e($meta['label'])
                . '" style="max-width: 100%; max-height: 80px; object-fit: contain;' . ($own === null ? ' opacity: .55;' : '') . '">';
            echo '</div>';
            echo '<div class="small text-muted mt-1">' . PluginCustombrandingToolbox::e($origin) . '</div>';
        } else {
            echo '<span class="badge bg-secondary-lt">' . PluginCustombrandingToolbox::e(__('GLPI default', 'custombranding')) . '</span>';
        }
        echo '</div>';

        echo '<div class="col-12 col-md-7 col-lg-5">';
        if ($canedit) {
            echo '<input type="file" class="form-control" id="' . PluginCustombrandingToolbox::e($id) . '" name="'
                . PluginCustombrandingToolbox::e($slot) . '" accept="'
                . PluginCustombrandingToolbox::e('.' . implode(',.', $meta['extensions'])) . '">';
            echo '<div class="small text-muted mt-1">' . PluginCustombrandingToolbox::e(sprintf(
                __('%1$s – max. %2$s', 'custombranding'),
                strtoupper(implode(', ', $meta['extensions'])),
                Toolbox::getSize($meta['max_size'])
            )) . '</div>';
            if ($own !== null) {
                echo '<label class="form-check mt-2 mb-0">'
                    . '<input type="checkbox" class="form-check-input" name="delete_' . PluginCustombrandingToolbox::e($slot) . '" value="1">'
                    . '<span class="form-check-label">' . PluginCustombrandingToolbox::e(__('Delete the current image', 'custombranding')) . '</span>'
                    . '</label>';
            }
        }
        echo '</div>';

        echo '</div>';
    }

    /**
     * Nom court d'une entité (sans ses parents).
     *
     * @param int $entities_id
     *
     * @return string
     */
    private static function getEntityName(int $entities_id): string
    {
        $entity = new Entity();
        return $entity->getFromDB($entities_id) ? (string) $entity->fields['name'] : (string) $entities_id;
    }

    /**
     * Enregistrement de l'onglet (front/entitylogo.form.php) : suppressions demandées,
     * puis nouveaux fichiers (prioritaires).
     *
     * @param array $post
     * @param array $files
     *
     * @return int Entité concernée (-1 si la demande est invalide)
     */
    public static function handlePost(array $post, array $files): int
    {
        $entities_id = isset($post['entities_id']) && ctype_digit((string) $post['entities_id'])
            ? (int) $post['entities_id']
            : -1;
        if (!self::canEditEntity($entities_id)) {
            Session::addMessageAfterRedirect(
                __("You don't have permission to perform this action."),
                false,
                ERROR
            );
            return -1;
        }

        $has_error = false;
        foreach (PluginCustombrandingImage::getSlots() as $slot => $meta) {
            if (!PluginCustombrandingImage::isValidEntitySlot($slot)) {
                continue;
            }
            if (!empty($post['delete_' . $slot])) {
                PluginCustombrandingImage::delete($slot, null, $entities_id);
            }

            $file = PluginCustombrandingConfig::getUploadedFile($files, $slot);
            if ($file === null) {
                continue;
            }
            try {
                PluginCustombrandingImage::store($slot, $file, $entities_id);
            } catch (RuntimeException $e) {
                $has_error = true;
                Session::addMessageAfterRedirect(
                    sprintf(__('%1$s: %2$s'), $meta['label'], $e->getMessage()),
                    false,
                    ERROR
                );
            }
        }

        if (!$has_error) {
            Session::addMessageAfterRedirect(__('Logos saved.', 'custombranding'), false, INFO);
        }
        return $entities_id;
    }
}
