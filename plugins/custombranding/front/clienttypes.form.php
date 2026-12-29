<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Onglet « Types » de la fiche d'une entité (GLPI 12) : types visibles, ajout et suppression.
 *
 * Réservé aux utilisateurs connectés (règle par défaut des scripts de plugin) ; le droit de
 * modifier l'entité est vérifié par PluginCustombrandingClienttypes, qui refuse un compte client.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!class_exists('Glpi\Kernel\Kernel', false)) {
    die("Sorry. You can't access this file directly"); // GLPI 10 : pas d'espace client
}

Session::checkRight('entity', UPDATE);

if (!Plugin::isPluginActive('custombranding')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

// Protection CSRF déjà assurée par GLPI (en-têtes Sec-Fetch-Site / Origin).
if (isset($_POST['update']) || isset($_POST['add_type']) || isset($_POST['delete_type'])) {
    $entities_id = PluginCustombrandingClienttypes::handlePost($_POST);
    if ($entities_id >= 0) {
        // Retour sur la fiche de l'entité (GLPI rouvre le dernier onglet affiché : « Types »).
        Html::redirect(Entity::getFormURLWithID($entities_id));
    }
}

Html::back();
