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
 * Champs masqués du ticket (création, modification, lecture seule), pour tous les profils
 * (GLPI 11 et 12). Mécanisme commun : PluginCustombrandingFormfields.
 *
 * Jamais proposés : la date d'ouverture, le statut, l'urgence, l'impact et la priorité.
 *
 *  - stockage : clé « ticket_fields_hidden » de la configuration (ex. ["externalid"]),
 *    chaîne vide = réglage d'origine (DEFAULTS, choix du 2026-12-24).
 *
 * Un champ rendu obligatoire par le gabarit de ticket reste affiché : sans lui, GLPI refuse
 * d'enregistrer. Les problèmes et les changements gardent tous leurs champs.
 *
 * Les rubriques « Éléments », « Niveaux de services » et « Liaisons » ne sont masquées qu'à la
 * création : sur un ticket existant, elles montrent l'équipement, les délais et les tickets liés.
 * « Éléments » reste aussi quand le ticket est ouvert depuis un équipement : il y est déjà.
 */
class PluginCustombrandingTicketfields extends PluginCustombrandingFormfields
{
    public const CONFIG_KEY = 'ticket_fields_hidden';

    public const SECTION = 'ticket_fields';

    /** Rubriques masquées à la création seulement : nom de la case => identifiant du bloc de GLPI. */
    private const SECTIONS = [
        '_items'          => 'items',
        '_service_levels' => 'service-levels',
        '_linked_objects' => 'linked_itilobjects',
    ];

    public const DEFAULTS = ['itilcategories_id', 'externalid', '_items', '_service_levels', '_linked_objects'];

    protected const FORMS = [
        'form[action*="/ticket.form.php"] #itil-data',
        // Lecture seule : panneau sans balise « form ». Seul un ticket a ce champ.
        '#itil-data:has([name="externalid"])',
    ];

    protected const FIELD_NAMES = [
        'type', 'itilcategories_id', 'requesttypes_id', 'locations_id',
        '_contracts_id', 'actiontime', 'externalid',
        '_items', '_service_levels', '_linked_objects',
    ];

    protected static function getSelector(string $field): string
    {
        $selector = isset(self::SECTIONS[$field])
            ? '.accordion-item:has(> #' . self::SECTIONS[$field] . '):is(.new-itil-object *)'
            : parent::getSelector($field);
        return $selector . ':not(:has(' . ($field === '_items' ? '.required, [name^="items_id["]' : '.required') . '))';
    }

    protected static function getCardTitle(): string
    {
        return __('Ticket form fields', 'custombranding');
    }

    public static function getChoices(): array
    {
        return [
            __('General', 'custombranding') => [
                'type'              => _n('Type', 'Types', 1),
                'itilcategories_id' => _n('Category', 'Categories', 1),
                'requesttypes_id'   => _n('Request source', 'Request sources', 1),
                'locations_id'      => _n('Location', 'Locations', 1),
            ],
            __('Follow-up', 'custombranding') => [
                '_contracts_id' => _n('Contract', 'Contracts', 1),
                'actiontime'    => __('Total duration'),
                'externalid'    => __('External ID'),
            ],
            __('Sections (new ticket only)', 'custombranding') => [
                '_items'          => _n('Item', 'Items', 2),
                '_service_levels' => _n('Service level', 'Service levels', 2),
                '_linked_objects' => _n('Linked assistance object', 'Linked assistance objects', 2),
            ],
        ];
    }
}
