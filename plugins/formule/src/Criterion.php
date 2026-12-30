<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use CommonDropdown;
use Session;
use Toolbox;

/**
 * Critère de service du catalogue (ex. support_n3).
 *
 * Le catalogue se gère uniquement ici (Configuration > Intitulés) : les
 * formules et les contrats ne font que cocher des critères existants.
 */
class Criterion extends CommonDropdown
{
    use SharedCatalog;

    public static function getTypeName($nb = 0)
    {
        return _n('Critère de service', 'Critères de service', $nb, 'formule');
    }

    public function getAdditionalFields()
    {
        return [
            [
                'name'  => 'code',
                'label' => __('Code unique', 'formule'),
                'type'  => 'text',
            ],
            [
                'name'  => 'plugin_formule_criterioncategories_id',
                'label' => CriterionCategory::getTypeName(1),
                'type'  => 'dropdownValue',
            ],
            [
                'name'  => 'ranking',
                'label' => __('Ordre', 'formule'),
                'type'  => 'integer',
                'min'   => 0,
            ],
            [
                'name'  => 'is_active',
                'label' => __('Active'),
                'type'  => 'bool',
            ],
        ];
    }

    public function rawSearchOptions()
    {
        $options = parent::rawSearchOptions();

        $options[] = [
            'id'       => '5001',
            'table'    => self::getTable(),
            'field'    => 'code',
            'name'     => __('Code unique', 'formule'),
            'datatype' => 'string',
        ];
        $options[] = [
            'id'       => '5002',
            'table'    => CriterionCategory::getTable(),
            'field'    => 'name',
            'name'     => CriterionCategory::getTypeName(1),
            'datatype' => 'dropdown',
        ];
        $options[] = [
            'id'       => '5003',
            'table'    => self::getTable(),
            'field'    => 'ranking',
            'name'     => __('Ordre', 'formule'),
            'datatype' => 'integer',
        ];
        $options[] = [
            'id'       => '5004',
            'table'    => self::getTable(),
            'field'    => 'is_active',
            'name'     => __('Active'),
            'datatype' => 'bool',
        ];

        return $options;
    }

    public function prepareInputForAdd($input)
    {
        $input = $this->checkCode($input);
        return $input === false ? false : parent::prepareInputForAdd($input);
    }

    public function prepareInputForUpdate($input)
    {
        $input = $this->checkCode($input);
        return $input === false ? false : parent::prepareInputForUpdate($input);
    }

    /**
     * Code obligatoire, normalisé (minuscules, a-z 0-9 _) et unique.
     */
    private function checkCode(array $input): array|false
    {
        if (!array_key_exists('code', $input) && !$this->isNewItem()) {
            return $input;
        }

        $code = strtolower(trim((string) ($input['code'] ?? '')));
        if (!preg_match('/^[a-z0-9_]+$/', $code)) {
            Session::addMessageAfterRedirect(
                __('Le code est obligatoire et ne contient que des minuscules, chiffres et « _ » (ex. support_n3).', 'formule'),
                false,
                ERROR
            );
            return false;
        }

        $where = ['code' => $code];
        if (!$this->isNewItem()) {
            $where['NOT'] = ['id' => $this->getID()];
        }
        if (countElementsInTable(self::getTable(), $where) > 0) {
            Session::addMessageAfterRedirect(
                sprintf(__('Le code « %s » est déjà utilisé.', 'formule'), $code),
                false,
                ERROR
            );
            return false;
        }

        $input['code'] = $code;
        return $input;
    }

    /**
     * Catalogue affiché dans les onglets « Formule » et « Contenu de l'offre » :
     * toutes les catégories (même vides, pour pouvoir y ajouter un critère) et leurs
     * critères actifs. Les critères sans catégorie valide sont regroupés à la fin.
     *
     * @return list<array{id:int, name:string, criteria:list<array{id:int, code:string, name:string, comment:string}>}>
     */
    public static function getBoardCatalog(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $categories = [];
        foreach (
            $DB->request([
                'FROM'  => CriterionCategory::getTable(),
                'ORDER' => ['ranking', 'name'],
            ]) as $row
        ) {
            $categories[(int) $row['id']] = [
                'id'       => (int) $row['id'],
                'name'     => (string) $row['name'],
                'criteria' => [],
            ];
        }

        $orphans = [];
        foreach (
            $DB->request([
                'FROM'  => self::getTable(),
                'WHERE' => ['is_active' => 1],
                'ORDER' => ['ranking', 'name'],
            ]) as $row
        ) {
            $criterion = [
                'id'      => (int) $row['id'],
                'code'    => (string) $row['code'],
                'name'    => (string) $row['name'],
                'comment' => (string) ($row['comment'] ?? ''),
            ];
            $categories_id = (int) $row['plugin_formule_criterioncategories_id'];
            if (isset($categories[$categories_id])) {
                $categories[$categories_id]['criteria'][] = $criterion;
            } else {
                $orphans[] = $criterion;
            }
        }

        $catalog = array_values($categories);
        if ($orphans !== []) {
            $catalog[] = ['id' => 0, 'name' => __('Sans catégorie', 'formule'), 'criteria' => $orphans];
        }
        return $catalog;
    }

    /**
     * @return int[] identifiants des critères actifs (ceux qu'affichent les onglets)
     */
    public static function getActiveIds(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => self::getTable(), 'WHERE' => ['is_active' => 1]]) as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    /**
     * Crée les critères saisis avec « Ajouter un critère » (onglets Formule et Contenu de l'offre).
     *
     * Un nom déjà présent dans le catalogue (casse et accents ignorés par MySQL) n'est pas
     * recréé : le critère existant est réutilisé, et réactivé s'il était inactif.
     * Le code unique est déduit du nom (ex. « Sauvegarde externalisée » → sauvegarde_externalisee).
     *
     * @param array<mixed> $rows new_criteria[n] = ['category' => id, 'name' => …, 'comment' => …]
     *
     * @return int[]|null identifiants créés ou réutilisés ; null si l'utilisateur ne peut pas créer de critère
     */
    public static function createFromPost(array $rows): ?array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $rows = array_values(array_filter(
            $rows,
            static fn($row): bool => is_array($row) && trim((string) ($row['name'] ?? '')) !== ''
        ));
        if ($rows === []) {
            return [];
        }
        if (!self::canCreate()) {
            Session::addMessageAfterRedirect(__('Vous n\'avez pas le droit d\'ajouter un critère au catalogue.', 'formule'), false, ERROR);
            return null;
        }

        $ids = [];
        foreach ($rows as $row) {
            $name    = mb_substr(trim((string) $row['name']), 0, 255);
            $comment = trim((string) ($row['comment'] ?? ''));

            $categories_id = (int) ($row['category'] ?? 0);
            if ($categories_id > 0 && countElementsInTable(CriterionCategory::getTable(), ['id' => $categories_id]) === 0) {
                $categories_id = 0;
            }

            $existing = null;
            foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['name' => $name], 'LIMIT' => 1]) as $found) {
                $existing = $found;
            }
            if ($existing !== null) {
                if (!$existing['is_active']) {
                    (new self())->update(['id' => (int) $existing['id'], 'is_active' => 1]);
                }
                $ids[] = (int) $existing['id'];
                continue;
            }

            $ranking = 0;
            foreach (
                $DB->request([
                    'SELECT' => 'ranking',
                    'FROM'   => self::getTable(),
                    'WHERE'  => ['plugin_formule_criterioncategories_id' => $categories_id],
                ]) as $other
            ) {
                $ranking = max($ranking, (int) $other['ranking']);
            }

            $criterion = new self();
            $id = (int) $criterion->add([
                'name'                                  => $name,
                'comment'                               => $comment,
                'code'                                  => self::generateCode($name),
                'plugin_formule_criterioncategories_id' => $categories_id,
                'ranking'                               => $ranking + 1,
                'is_active'                             => 1,
            ]);
            if ($id <= 0) {
                // Message d'erreur déjà affiché par prepareInputForAdd().
                continue;
            }
            Session::addMessageAfterRedirect(sprintf(__('Critère « %s » ajouté au catalogue.', 'formule'), $name));
            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Code unique déduit du nom : minuscules, chiffres et « _ », suffixe _2, _3… si déjà pris.
     */
    private static function generateCode(string $name): string
    {
        $base = preg_replace('/[^a-z0-9]+/', '_', strtolower(Toolbox::slugify($name, 'critere_')));
        $base = substr(trim((string) $base, '_'), 0, 90);
        if ($base === '') {
            $base = 'critere';
        }

        $code   = $base;
        $suffix = 2;
        while (countElementsInTable(self::getTable(), ['code' => $code]) > 0) {
            $code = $base . '_' . $suffix++;
        }
        return $code;
    }
}
