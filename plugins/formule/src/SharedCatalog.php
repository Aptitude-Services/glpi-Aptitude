<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

/**
 * Intitulé du catalogue des formules, commun à tous les clients : un compte client peut le lire,
 * jamais l'ajouter, le modifier ni le supprimer, même avec le droit « Intitulés ».
 */
trait SharedCatalog
{
    public static function canCreate(): bool
    {
        return !ClientAccount::isClient() && parent::canCreate();
    }

    public static function canUpdate(): bool
    {
        return !ClientAccount::isClient() && parent::canUpdate();
    }

    public static function canDelete(): bool
    {
        return !ClientAccount::isClient() && parent::canDelete();
    }

    public static function canPurge(): bool
    {
        return !ClientAccount::isClient() && parent::canPurge();
    }
}
