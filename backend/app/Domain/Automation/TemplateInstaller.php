<?php

namespace App\Domain\Automation;

use App\Models\AutomationRule;
use App\Models\User;
use InvalidArgumentException;

/**
 * Puts a template into a workspace as an ordinary rule, switched OFF and never approved.
 *
 * The one door for it: the gallery's "add" button, a project being set up from a specialised template (real
 * estate, for one) and any future pack all call this, so every installed rule is born off, carries its template's
 * key, names its notifications, and is audited the same way. Installing never runs anything and never reaches a
 * lead; the rule runs only after an admin has seen its preview and approved it (see the update endpoint).
 *
 * Runs inside the tenant context of the caller (the model is tenant-scoped).
 */
class TemplateInstaller
{
    /**
     * @return array{rule: AutomationRule, restored: bool}
     *
     * @throws InvalidArgumentException when the template is unknown or already installed
     */
    public function install(string $key, ?User $by = null): array
    {
        if (! RuleTemplates::has($key)) {
            throw new InvalidArgumentException('unknown_template');
        }

        $template = RuleTemplates::get($key);
        $existing = AutomationRule::withTrashed()->where('template_key', $key)->first();

        if ($existing && ! $existing->trashed()) {
            throw new InvalidArgumentException('already_installed');
        }

        $attributes = [
            'name' => $template['name'],
            'trigger' => $template['trigger'],
            'priority' => $template['priority'],
            'schedule' => $template['schedule'] ?? null,
            'conditions' => $template['conditions'],
            'actions' => $this->stampRuleName($template['actions'], $template['name']),
            'is_enabled' => false,
            'mode' => $template['mode'] ?? AutomationRule::MODE_AUTO,
        ];

        // Deleted once and wanted back: the old row still holds the key, so it returns as the template says today.
        if ($existing) {
            $existing->restore();
            $existing->forceFill($attributes + ['approved_by' => null, 'approved_at' => null, 'approved_hash' => null, 'approved_match_count' => null])->save();

            return ['rule' => $existing->refresh(), 'restored' => true];
        }

        $rule = AutomationRule::create($attributes + ['template_key' => $key, 'created_by' => $by?->id]);

        return ['rule' => $rule, 'restored' => false];
    }

    /** Notifications carry the rule's name, stamped at install so a later rename does not rewrite old alerts. */
    private function stampRuleName(array $actions, string $ruleName): array
    {
        return array_map(
            fn (array $action) => ($action['type'] ?? '') === 'notify' ? $action + ['rule_name' => $ruleName] : $action,
            $actions,
        );
    }
}
