<?php

declare(strict_types=1);

namespace App\Admin\UI\Support;

use App\Admin\Security\AdminModuleGate;
use App\Bot\Application\BotContentRegistry;
use App\Entity\BotButtonLabel;
use App\Entity\BotMessageTemplate;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * PM3b-4 (docs/design/product-modules.md 4.7, "Texts"): the Bot Texts rows of a disabled module are left out of the
 * two lists, and their pages answer 404 (detail, edit, delete, or a new row with such a key). The rows stay, unchanged.
 * The texts of each module: BotContentRegistry::MODULE_MESSAGE_KEYS and MODULE_BUTTON_KEYS.
 */
final class BotTextModules
{
    private const PARAMETER = 'pm3b4HiddenKeys';

    public function __construct(
        private readonly AdminModuleGate $modules,
        private readonly BotContentRegistry $registry,
    ) {
    }

    /**
     * @return list<string> the message template keys hidden now (none while every module is on)
     */
    public function hiddenMessageKeys(): array
    {
        return $this->modules->moduleEnabled(AdminModuleGate::VPN) ? [] : $this->registry->moduleMessageKeys(AdminModuleGate::VPN);
    }

    /**
     * @return list<string> the button label keys hidden now
     */
    public function hiddenButtonKeys(): array
    {
        return $this->modules->moduleEnabled(AdminModuleGate::VPN) ? [] : $this->registry->moduleButtonKeys(AdminModuleGate::VPN);
    }

    /**
     * @param list<string> $keys
     */
    public static function exclude(QueryBuilder $queryBuilder, array $keys): QueryBuilder
    {
        if ([] !== $keys) {
            $alias = $queryBuilder->getRootAliases()[0];
            $queryBuilder->andWhere(sprintf('%s.key NOT IN (:%s)', $alias, self::PARAMETER))->setParameter(self::PARAMETER, $keys);
        }

        return $queryBuilder;
    }

    /**
     * 404 when the page's row (or the row being created) has a hidden key.
     *
     * @param AdminContext<object>|null $context
     * @param list<string>              $keys
     */
    public static function denyHidden(?AdminContext $context, array $keys): void
    {
        $row = $context?->getEntity()->getInstance();
        if ($row instanceof BotMessageTemplate || $row instanceof BotButtonLabel) {
            self::denyKey($row->getKey(), $keys);
        }
    }

    /**
     * @param list<string> $keys
     */
    public static function denyKey(?string $key, array $keys): void
    {
        if (null !== $key && in_array($key, $keys, true)) {
            throw new NotFoundHttpException('This text belongs to a disabled module.');
        }
    }
}
