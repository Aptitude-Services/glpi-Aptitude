<?php

/**
 * -------------------------------------------------------------------------
 * Périmètre – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Configuration > Plugins > Périmètre client : types d'ordinateur
 * comptés dans la famille « Serveurs » (les autres sont des postes de travail).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Application\View\TemplateRenderer;
use Glpi\Exception\Http\NotFoundHttpException;
use GlpiPlugin\Perimetre\Family;

// Fichier inclus depuis un contrôleur : les variables globales ne sont pas dans la portée.
/** @var array $CFG_GLPI */
global $CFG_GLPI;

Session::checkRight('config', UPDATE);

if (!Plugin::isPluginActive('perimetre')) {
    throw new NotFoundHttpException();
}

$url = $CFG_GLPI['root_doc'] . '/plugins/perimetre/front/config.form.php';

// Protection CSRF assurée par le noyau GLPI avant d'arriver ici.
if (isset($_POST['save'])) {
    Family::saveServerTypeIds((array) ($_POST['server_computertypes'] ?? []));
    Session::addMessageAfterRedirect(__('Types d\'ordinateur « serveurs » enregistrés.', 'perimetre'));
    Html::redirect($url);
}

$template = <<<'TWIG'
{% import 'components/form/fields_macros.html.twig' as fields %}
<form method="post" action="{{ url }}">
    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><i class="ti ti-server me-2" aria-hidden="true"></i>{{ title }}{{ call('GlpiPlugin\\Perimetre\\Hint::icon', [help])|raw }}</h3>
        </div>
        <div class="card-body">
            <input type="hidden" name="server_computertypes[]" value="0">
            {{ fields.dropdownField('ComputerType', 'server_computertypes[]', server_types, label, {
                'multiple': true,
                'values': server_types,
                'is_horizontal': false,
                'full_width': true,
            }) }}
        </div>
        <div class="card-footer text-end">
            <button type="submit" name="save" value="1" class="btn btn-primary">
                <i class="ti ti-device-floppy me-1" aria-hidden="true"></i>{{ save_label }}
            </button>
        </div>
    </div>
</form>
TWIG;

Html::header(__('Périmètre client', 'perimetre'), '', 'config', 'plugin');
echo TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
    'url'          => $url,
    'title'        => __('Ordinateurs classés en « Serveurs »', 'perimetre'),
    'label'        => __('Types d\'ordinateur', 'perimetre'),
    'server_types' => Family::getServerTypeIds(),
    'help'         => Family::isServerTypeListSaved()
        ? __('Les ordinateurs de ces types forment la famille « Serveurs » ; tous les autres sont des « Postes de travail ».', 'perimetre')
        : __('Liste pas encore enregistrée : elle est déduite des noms (Serveur, Server, Machine virtuelle…), y compris pour les types créés plus tard par l\'inventaire. Une fois enregistrée, elle ne change plus seule.', 'perimetre'),
    'save_label'   => _x('button', 'Save'),
]);
Html::footer();
