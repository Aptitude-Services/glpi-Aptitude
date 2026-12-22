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
 * Table de hooks « type d'objet => fonction » avec une fonction par défaut.
 *
 * GLPI cherche la fonction d'un hook d'objet (pre_item_add, pre_item_update, item_can) par
 * type exact, sans joker. Une règle pour tous les types (« Récursif », historique par l'API)
 * passe par le défaut.
 * La fonction propre à un type est appelée ensuite, si la création n'a pas été refusée.
 */
class PluginCustombrandingClientitemhooks implements ArrayAccess
{
    /** @var array<string, callable> */
    private $specific;

    /** @var callable */
    private $common;

    public function __construct(callable $common, array $specific)
    {
        $this->common   = $common;
        $this->specific = $specific;
    }

    public function offsetExists($offset): bool
    {
        return true;
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        $common   = $this->common;
        $specific = $this->specific[$offset] ?? null;

        return static function ($item) use ($common, $specific): void {
            $common($item);
            if ($specific !== null) {
                $specific($item);
            }
        };
    }

    public function offsetSet($offset, $value): void
    {
        $this->specific[$offset] = $value;
    }

    public function offsetUnset($offset): void
    {
        unset($this->specific[$offset]);
    }
}
