<?php

/**
 * -------------------------------------------------------------------------
 * Périmètre – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Perimetre;

use Glpi\DBAL\JsonFieldInterface;
use Override;

/**
 * Réglage du champ « Équipement du client » de la destination ticket :
 * rattacher ou non l'équipement choisi (oui par défaut).
 */
final class ClientEquipmentFieldConfig implements JsonFieldInterface
{
    public const ENABLED = 'enabled';

    public function __construct(private bool $enabled = true) {}

    #[Override]
    public static function jsonDeserialize(array $data): self
    {
        return new self(filter_var($data[self::ENABLED] ?? true, FILTER_VALIDATE_BOOLEAN));
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [self::ENABLED => $this->enabled];
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }
}
