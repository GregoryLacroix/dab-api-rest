<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Fresques sur devis : facture d'acompte, solde payable en ligne et facture de solde.
 */
final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Devis : adresse de facturation, acompte encaissé, factures d’acompte et de solde, paiement du solde';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quote_request ADD deposit_paid_cents INT DEFAULT NULL, ADD billing_address JSON DEFAULT NULL, '
            .'ADD deposit_invoice_number VARCHAR(20) DEFAULT NULL, ADD deposit_invoiced_at DATETIME DEFAULT NULL, '
            .'ADD balance_requested_at DATETIME DEFAULT NULL, ADD balance_session_id VARCHAR(255) DEFAULT NULL, '
            .'ADD balance_payment_intent_id VARCHAR(255) DEFAULT NULL, ADD balance_paid_at DATETIME DEFAULT NULL, '
            .'ADD balance_invoice_number VARCHAR(20) DEFAULT NULL, ADD balance_invoiced_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_D478271BA364922A ON quote_request (deposit_invoice_number)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_D478271B399CEAFD ON quote_request (balance_session_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_D478271BC38AAFEC ON quote_request (balance_invoice_number)');
        // Acomptes déjà encaissés avant cette version : montant d'après le devis
        $this->addSql('UPDATE quote_request SET deposit_paid_cents = ROUND(amount_cents * deposit_percent / 100) WHERE deposit_paid_at IS NOT NULL AND amount_cents IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_D478271BA364922A ON quote_request');
        $this->addSql('DROP INDEX UNIQ_D478271B399CEAFD ON quote_request');
        $this->addSql('DROP INDEX UNIQ_D478271BC38AAFEC ON quote_request');
        $this->addSql('ALTER TABLE quote_request DROP deposit_paid_cents, DROP billing_address, DROP deposit_invoice_number, DROP deposit_invoiced_at, '
            .'DROP balance_requested_at, DROP balance_session_id, DROP balance_payment_intent_id, DROP balance_paid_at, DROP balance_invoice_number, DROP balance_invoiced_at');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
