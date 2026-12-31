<?php

/**
 * -------------------------------------------------------------------------
 * Périmètre – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Perimetre;

/**
 * Explication d'un libellé : petite icône, texte au survol, au clavier ou au toucher.
 */
final class Hint
{
    /**
     * Le texte est dans « title », pas dans « data-bs-title » : GLPI prépare les nouvelles
     * info-bulles à chaque requête Ajax, et ne saute que celles dont il a déjà retiré « title ».
     */
    public static function icon(string $text): string
    {
        // Dans un <label>, toucher l'icône ne doit pas activer le champ.
        return ' <span class="text-muted ms-1" tabindex="0" role="img" onclick="event.preventDefault()"'
            . ' aria-label="' . htmlescape($text) . '" title="' . htmlescape($text) . '"'
            . ' data-bs-toggle="tooltip" data-bs-trigger="hover focus" data-bs-placement="top">'
            . '<i class="ti ti-info-circle" aria-hidden="true"></i></span>';
    }
}
