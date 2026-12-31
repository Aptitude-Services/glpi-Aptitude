<?php

/**
 * -------------------------------------------------------------------------
 * Rapport – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Rapport;

use CommonGLPI;
use Html;
use Profile;
use Session;
use Twig\Markup;

/**
 * Onglet « Rapports » dans Administration > Profils :
 * Lire / Créer / Modifier / Supprimer / Valider.
 *
 * Exemple de répartition : ingénieurs = Lire + Créer + Modifier ;
 * responsables = idem + Valider (ils ne pourront jamais valider leurs propres rapports).
 *
 * Profil de l'interface simplifiée (clients) : Lire + Confirmer la réception
 * seulement (Report::getRights('helpdesk')), sans le COMEX.
 */
class ProfileTab extends CommonGLPI
{
    public static string $rightname = 'profile';

    public static function getTypeName($nb = 0)
    {
        return Report::getTypeName(2);
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Profile && in_array($item->fields['interface'] ?? '', ['central', 'helpdesk'], true)) {
            return self::createTabEntry(Report::getTypeName(2), 0, $item::class, Report::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!($item instanceof Profile)) {
            return false;
        }

        $canedit  = Session::haveRight('profile', UPDATE);
        $helpdesk = ($item->fields['interface'] ?? '') === 'helpdesk';

        // Charge les valeurs actuelles (le profil ne connaît pas encore les droits du plugin).
        $profile = new Profile();
        $profile->getFromDB($item->getID());
        $rights  = \ProfileRight::getProfileRights($item->getID(), [Report::$rightname, Comex::$rightname]);
        $profile->fields[Report::$rightname] = (int) ($rights[Report::$rightname] ?? 0);
        $profile->fields[Comex::$rightname]  = (int) ($rights[Comex::$rightname] ?? 0);

        echo '<div class="p-3">';
        if ($canedit) {
            echo '<form method="post" action="' . htmlescape(Profile::getFormURL()) . '">';
        }

        $profile->displayRightsChoiceMatrix(
            [[
                'itemtype' => Report::class,
                'label'    => Report::getTypeName(2),
                'field'    => Report::$rightname,
                'rights'   => (new Report())->getRights($helpdesk ? 'helpdesk' : 'central'),
            ]],
            [
                'canedit' => $canedit,
                'title'   => self::matrixTitle(
                    __('Rapports d\'intervention', 'rapport'),
                    $helpdesk
                        ? __('Le client voit les rapports une fois envoyés : dans l\'onglet « Rapport curatif » de son ticket et dans son menu « Rapports ». Les droits modifiés s\'appliquent à la reconnexion.', 'rapport')
                        : ''
                ),
            ]
        );

        // Le droit COMEX n'a d'effet que si ce profil est attribué sur l'entité racine, en récursif.
        if (!$helpdesk) {
            $profile->displayRightsChoiceMatrix(
                [[
                    'itemtype' => Comex::class,
                    'label'    => Comex::getTypeName(),
                    'field'    => Comex::$rightname,
                    'rights'   => [READ => __('Read')],
                ]],
                [
                    'canedit' => $canedit,
                    'title'   => self::matrixTitle(
                        __('Synthèse de direction', 'rapport'),
                        __('Le COMEX n\'est accessible qu\'aux utilisateurs à qui ce profil est attribué sur l\'entité racine, en récursif, et seulement lorsque l\'entité active est la racine. Ailleurs, il est entièrement masqué.', 'rapport')
                    ),
                ]
            );
        }

        if ($canedit) {
            echo '<input type="hidden" name="id" value="' . (int) $item->getID() . '">';
            echo '<div class="text-center mt-2"><button type="submit" name="update" value="1" class="btn btn-primary">'
                . htmlescape(_x('button', 'Save')) . '</button></div>';
            Html::closeForm();
        }
        echo '</div>';

        return true;
    }

    /** Titre d'un tableau de droits, avec son icône d'aide (HTML déjà échappé). */
    private static function matrixTitle(string $title, string $help): Markup
    {
        return new Markup(htmlescape($title) . ($help === '' ? '' : Hint::icon($help)), 'UTF-8');
    }
}
