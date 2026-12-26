<?php

/*
 * The pieces of the interface a workspace can show or hide, one by one.
 *
 * `config/permissions.php` says what a person may DO in an area. This says what they may SEE of it:
 * a page, a section of a page, a widget, one KPI, a chart, a field, an action button, a section of
 * a report. A workspace turns any of them off for a role, a project or a person
 * (`permission_rules`, permission `ui:<key>`), and the interface does not render what is off.
 *
 *   kind      page · section · widget · kpi · chart · field · action · report_section
 *   needs     permissions the element is built from: without any one of them it is off whatever the
 *             rules say (a revenue chart is never shown to somebody who may not see revenue)
 *   scrub     response keys the API removes when the element is off, on the paths given — so hiding a
 *             field is the server's act too, not only the page's
 */
return [
    'kinds' => ['page', 'section', 'widget', 'kpi', 'chart', 'field', 'action', 'report_section'],

    'elements' => [
        // Pages
        'page.dashboard' => ['kind' => 'page', 'needs' => ['dashboard.view']],
        'page.leads' => ['kind' => 'page', 'needs' => ['leads.view']],
        'page.visits' => ['kind' => 'page', 'needs' => ['visits.view']],
        'page.reservations' => ['kind' => 'page', 'needs' => ['reservations.view']],
        'page.campaigns' => ['kind' => 'page', 'needs' => ['campaigns.view']],
        'page.tracking' => ['kind' => 'page', 'needs' => ['tracking.view']],
        'page.partners' => ['kind' => 'page', 'needs' => ['partners.view']],
        'page.reports' => ['kind' => 'page', 'needs' => ['analytics.view']],
        'page.automation' => ['kind' => 'page', 'needs' => ['automation.view']],
        'page.audit' => ['kind' => 'page', 'needs' => ['audit.view']],

        // Dashboard
        'dashboard.widget.holding' => ['kind' => 'widget', 'needs' => ['dashboard.view']],
        'dashboard.widget.journey' => ['kind' => 'widget', 'needs' => ['dashboard.view']],
        'dashboard.widget.board' => ['kind' => 'widget', 'needs' => ['dashboard.view']],
        'dashboard.widget.operations_home' => ['kind' => 'widget', 'needs' => ['dashboard.view']],
        'dashboard.widget.ops_pulse' => ['kind' => 'widget', 'needs' => ['dashboard.view']],
        'dashboard.widget.insights' => ['kind' => 'widget', 'needs' => ['analytics.view']],
        'dashboard.widget.recommendations' => ['kind' => 'widget', 'needs' => ['analytics.view']],
        'dashboard.widget.manager' => ['kind' => 'widget', 'needs' => ['analytics.view']],
        'dashboard.widget.today' => ['kind' => 'widget', 'needs' => ['dashboard.view']],
        'dashboard.kpi.leads_today' => ['kind' => 'kpi', 'needs' => ['analytics.view']],
        'dashboard.kpi.qualified' => ['kind' => 'kpi', 'needs' => ['analytics.view']],
        'dashboard.kpi.overdue' => ['kind' => 'kpi', 'needs' => ['analytics.view']],
        'dashboard.kpi.stalled' => ['kind' => 'kpi', 'needs' => ['analytics.view']],
        'dashboard.kpi.response' => ['kind' => 'kpi', 'needs' => ['analytics.view']],
        'dashboard.kpi.appointment_rate' => ['kind' => 'kpi', 'needs' => ['analytics.view']],
        'dashboard.kpi.conversion' => ['kind' => 'kpi', 'needs' => ['analytics.view']],
        'dashboard.kpi.period' => ['kind' => 'kpi', 'needs' => ['analytics.view']],
        'dashboard.kpi.revenue' => ['kind' => 'kpi', 'needs' => ['revenue.view'], 'scrub' => ['paths' => ['dashboard', 'dashboard/*'], 'keys' => ['revenue', 'revenue_today', 'won_value']]],
        'dashboard.chart.funnel' => ['kind' => 'chart', 'needs' => ['dashboard.view']],
        'dashboard.chart.velocity' => ['kind' => 'chart', 'needs' => ['dashboard.view']],
        'dashboard.chart.campaign_quality' => ['kind' => 'chart', 'needs' => ['analytics.view']],
        'dashboard.chart.platforms' => ['kind' => 'chart', 'needs' => ['analytics.view']],
        'dashboard.chart.lead_quality' => ['kind' => 'chart', 'needs' => ['dashboard.view']],
        'dashboard.chart.response_time' => ['kind' => 'chart', 'needs' => ['dashboard.view']],
        'dashboard.chart.revenue_by_quality' => ['kind' => 'chart', 'needs' => ['revenue.view']],

        // Campaigns
        'campaigns.field.budget' => ['kind' => 'field', 'needs' => ['spend.view'], 'scrub' => ['paths' => ['campaigns', 'campaigns/*'], 'keys' => ['daily_budget', 'budget', 'lifetime_budget']]],
        'campaigns.field.spend' => ['kind' => 'field', 'needs' => ['spend.view'], 'scrub' => ['paths' => ['campaigns', 'campaigns/*'], 'keys' => ['spend', 'spend_source', 'budget_spent']]],
        'campaigns.field.roas' => ['kind' => 'field', 'needs' => ['spend.view', 'revenue.view'], 'scrub' => ['paths' => ['campaigns', 'campaigns/*'], 'keys' => ['roas']]],
        'campaigns.field.cost_per' => ['kind' => 'field', 'needs' => ['spend.view'], 'scrub' => ['paths' => ['campaigns', 'campaigns/*'], 'keys' => ['cpl', 'cpql', 'cpa', 'cac', 'cost_per_appointment', 'cost_per_interested', 'cost_per_visit', 'cost_per_reservation']]],
        // What an ad or a campaign earned and the profit after its spend (recorded deal values of won leads minus ad spend).
        'creatives.field.revenue' => ['kind' => 'field', 'needs' => ['revenue.view'], 'scrub' => ['paths' => ['creatives', 'creatives/*', 'campaigns', 'campaigns/*'], 'keys' => ['revenue', 'profit', 'won_unpriced']]],
        'campaigns.section.revenue' => ['kind' => 'section', 'needs' => ['revenue.view']],
        'campaigns.action.pause' => ['kind' => 'action', 'needs' => ['campaigns.execute']],
        'campaigns.action.budget' => ['kind' => 'action', 'needs' => ['campaigns.execute']],
        'campaigns.action.sync' => ['kind' => 'action', 'needs' => ['campaigns.execute']],

        // A lead
        'lead.field.phone' => ['kind' => 'field', 'needs' => ['contacts.view'], 'scrub' => ['paths' => ['leads', 'leads/*', 'work/*', 'appointments', 'appointments/*', 'follow-ups', 'follow-ups/*', 'pipeline'], 'keys' => ['phone', 'phone_normalized', 'whatsapp', 'lead_phone']]],
        'lead.field.email' => ['kind' => 'field', 'needs' => ['contacts.view'], 'scrub' => ['paths' => ['leads', 'leads/*', 'work/*', 'appointments', 'appointments/*', 'follow-ups', 'follow-ups/*', 'pipeline'], 'keys' => ['email', 'lead_email']]],
        'lead.field.deal_value' => ['kind' => 'field', 'needs' => ['revenue.view'], 'scrub' => ['paths' => ['leads', 'leads/*', 'work/*', 'pipeline'], 'keys' => ['deal_value', 'deal_value_minor', 'deal_value_total', 'deal_value_unpriced']]],
        'lead.action.reassign' => ['kind' => 'action', 'needs' => ['leads.execute']],
        'lead.action.export' => ['kind' => 'action', 'needs' => ['leads.export']],

        // Partners
        'partners.field.commission' => ['kind' => 'field', 'needs' => ['revenue.view']],
        'partners.section.statement' => ['kind' => 'section', 'needs' => ['partners.view']],

        // Report sections
        'report.section.kpi_volume' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.kpi_cost' => ['kind' => 'report_section', 'needs' => ['spend.view']],
        'report.section.kpi_revenue' => ['kind' => 'report_section', 'needs' => ['revenue.view']],
        'report.section.funnel' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.trend' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.platforms' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.campaigns' => ['kind' => 'report_section', 'needs' => ['campaigns.view']],
        'report.section.team' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.interested' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.qualification' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.visits' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.reservations' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.attribution' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.automation' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.tracking_health' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.insights' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.statement' => ['kind' => 'report_section', 'needs' => ['partners.view', 'revenue.view']],
        'report.section.recommendations' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        // The management report's four pages. Marketing carries the cost, sales the revenue: each needs what it is built from.
        'report.section.exec_marketing' => ['kind' => 'report_section', 'needs' => ['analytics.view', 'spend.view']],
        'report.section.exec_sales' => ['kind' => 'report_section', 'needs' => ['analytics.view', 'revenue.view']],
        'report.section.exec_automation' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.exec_tracking' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        // This period against the one before. Its money rows leave with the cost and revenue sections, whatever else is on.
        'report.section.comparison' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        // Sales intelligence. Their cost and revenue figures leave with the cost and revenue sections, whatever else is on.
        'report.section.sales_intel' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.sales_breakdown' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.loss_reasons' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.automation_share' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        // Lead quality along the chain, and marketing against sales. Their cost and revenue figures leave with the cost and revenue sections.
        'report.section.quality' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.marketing_sales' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        // The real-estate sales template. Its cost and value figures leave with the cost and revenue sections.
        'report.section.real_estate' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.decision_metrics' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        // The ads and the tracking links. Ad cost leaves with the cost section, whatever else is on.
        'report.section.breakdown' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.ads' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.forms' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.ad_comparison' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.content' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.sales_funnel' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
        'report.section.site' => ['kind' => 'report_section', 'needs' => ['analytics.view']],
    ],
];
