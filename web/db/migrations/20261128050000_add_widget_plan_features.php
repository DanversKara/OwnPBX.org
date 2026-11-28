<?php

declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

/**
 * Plan flags for web widgets and business cards (1.75.90).
 *
 * These two were admin-only until now. Giving resellers and chosen roles their own
 * sub-accounts means a plan has to be able to grant them, and a plan grants a module
 * through a feat_* column on plg_billing_plans (see Billing::MODULE_FEATURES).
 *
 * What makes that safe is ownership rather than prohibition: both tables carry
 * owner_extension, BillingRoleBridge filters every list by it, and every mutation is checked
 * against the stored row - so a subscriber has widgets and cards of their own and can
 * neither see nor touch anybody else's.
 *
 * Guarded like the migration that added the other seven: the billing plugin may never have
 * been enabled, in which case there is no table and nothing to do.
 */
final class AddWidgetPlanFeatures extends AbstractMigration
{
    private const PLAN_FLAGS = ['feat_web_widgets', 'feat_business_cards'];

    public function up(): void
    {
        if (!$this->hasTable('plg_billing_plans')) {
            return;
        }
        $plans = $this->table('plg_billing_plans');
        foreach (self::PLAN_FLAGS as $flag) {
            if (!$plans->hasColumn($flag)) {
                // Default false: no existing plan starts handing out a feature its
                // subscribers were never sold.
                $plans->addColumn($flag, 'boolean', ['null' => false, 'default' => false]);
            }
        }
        $plans->update();

        self::clearInertRoleGrants($this);
    }

    /**
     * Clears any role permission rows for these two modules.
     *
     * While they were admin-only, the circuit breaker ignored such rows: the Roles page
     * offers every module, so a "select all" could leave rows behind that did nothing.
     * Taking the modules out of the breaker makes every one of those rows live at once -
     * silently granting widgets and cards to whichever roles happened to have been ticked
     * at some point. Nobody can have intended them to work, because they never did.
     *
     * So access starts from zero and is granted deliberately, by plan or on the Roles page.
     * Nothing anyone is using is lost: a row that was inert yesterday was not in use.
     */
    private static function clearInertRoleGrants(AbstractMigration $m): void
    {
        if (!$m->hasTable('sys_role_permissions')) {
            return;
        }
        $m->execute(
            "DELETE FROM sys_role_permissions WHERE module_key IN ('web_widgets', 'business_cards')"
        );
    }

    public function down(): void
    {
        if (!$this->hasTable('plg_billing_plans')) {
            return;
        }
        $plans = $this->table('plg_billing_plans');
        foreach (self::PLAN_FLAGS as $flag) {
            if ($plans->hasColumn($flag)) {
                $plans->removeColumn($flag);
            }
        }
        $plans->update();
    }
}
