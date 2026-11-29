<?php

declare(strict_types=1);

namespace Nowo\AuditKitBundle\Seal\Dbal;

use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Nowo\AuditKitBundle\Seal\SealSchema;

/**
 * Since 2.3: adds the chain tables to the schema generated for the entity manager that maps the action log
 * (`doctrine:migrations:diff`, `doctrine:schema:update`).
 *
 * @internal
 *
 * @since 2.3.0
 */
final readonly class SealSchemaListener
{
    /**
     * @param class-string $entityClass
     */
    public function __construct(
        private SealSchema $schema,
        private string $entityClass,
    ) {
    }

    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        if ($args->getEntityManager()->getMetadataFactory()->isTransient($this->entityClass)) {
            return;
        }

        $this->schema->addTo($args->getSchema());
    }
}
