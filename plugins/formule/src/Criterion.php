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

/**
 * Critère de service du catalogue (ex. support_n3).
 *
 * Le catalogue se gère uniquement ici (Configuration > Intitulés) : les
 * formules et les contrats ne font que cocher des critères existants.
 */
class Criterion extends CommonDropdown
{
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
     * Critères actifs, groupés par catégorie, dans l'ordre d'affichage.
     *
     * @return array<string, array<int, array{id:int, code:string, name:string, comment:string}>>
     *         nom de catégorie => critères
     */
    public static function getActiveByCategory(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $iterator = $DB->request([
            'SELECT'    => [
                self::getTable() . '.id',
                self::getTable() . '.code',
                self::getTable() . '.name',
                self::getTable() . '.comment',
                CriterionCategory::getTable() . '.name AS category',
            ],
            'FROM'      => self::getTable(),
            'LEFT JOIN' => [
                CriterionCategory::getTable() => [
                    'ON' => [
                        CriterionCategory::getTable() => 'id',
                        self::getTable()              => 'plugin_formule_criterioncategories_id',
                    ],
                ],
            ],
            'WHERE'     => [self::getTable() . '.is_active' => 1],
            'ORDER'     => [
                CriterionCategory::getTable() . '.ranking',
                CriterionCategory::getTable() . '.name',
                self::getTable() . '.ranking',
                self::getTable() . '.name',
            ],
        ]);

        $groups = [];
        foreach ($iterator as $row) {
            $category = (string) ($row['category'] ?? '') ?: __('Sans catégorie', 'formule');
            $groups[$category][] = [
                'id'      => (int) $row['id'],
                'code'    => (string) $row['code'],
                'name'    => (string) $row['name'],
                'comment' => (string) ($row['comment'] ?? ''),
            ];
        }
        return $groups;
    }
}
