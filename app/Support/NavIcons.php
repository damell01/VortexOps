<?php

namespace App\Support;

/**
 * The small icon beside each menu link, desktop and phone, looked up by the
 * link's label so a link carries one without every menu entry naming it.
 * A link that names its own icon keeps it.
 */
class NavIcons
{
    public const ICONS = [
        'Marketplace Sales' => 'heroicon-o-shopping-bag',
        'My Charges' => 'heroicon-o-receipt-percent',
        'Inventory Search' => 'heroicon-o-magnifying-glass',
        'Scan Inventory' => 'heroicon-o-qr-code',
        'Product Insights' => 'heroicon-o-chart-pie',
        'Recently Deleted' => 'heroicon-o-trash',
        'Payouts' => 'heroicon-o-banknotes',
        'Year-end pay (1099)' => 'heroicon-o-document-text',
        'Ledger Charges' => 'heroicon-o-receipt-percent',
        'Uncharged Ledgers' => 'heroicon-o-clipboard-document-list',
        'My Timekeeping' => 'heroicon-o-clock',
        'Accounting Reports' => 'heroicon-o-chart-bar',
        'Totals / Profit Report' => 'heroicon-o-arrow-trending-up',
        'Monthly Operating Expenses' => 'heroicon-o-receipt-percent',
        'Message Audit' => 'heroicon-o-chat-bubble-left-right',
        'Whatnot Sync Monitor' => 'heroicon-o-signal',
        'No-Show Cleanup' => 'heroicon-o-trash',
        'Velocity Analytics' => 'heroicon-o-bolt',
        'Streamer Login Notifications' => 'heroicon-o-bell',
        'Whatnot API Control Center' => 'heroicon-o-cog-6-tooth',
        'Whatnot API Changes' => 'heroicon-o-arrow-path',
        'All Shows' => 'heroicon-o-tv',
        'My Pay' => 'heroicon-o-banknotes',
        // Shows
        'Shows Overview' => 'heroicon-o-tv',
        'Show Calendar' => 'heroicon-o-calendar-days',
        'Show Leaderboard' => 'heroicon-o-trophy',
        'Log a Show' => 'heroicon-o-pencil-square',
        'Channel Review' => 'heroicon-o-signal',
        'Stream Review' => 'heroicon-o-user-group',
        'Whatnot Sheet Check' => 'heroicon-o-table-cells',
        'Show Report Inbox' => 'heroicon-o-inbox-arrow-down',
        'Streamer Directory' => 'heroicon-o-identification',
        // Inventory
        'Overview' => 'heroicon-o-squares-2x2',
        'All Inventory' => 'heroicon-o-cube',
        'Receive Inventory' => 'heroicon-o-truck',
        'Inventory History' => 'heroicon-o-clock',
        'Locations & Vendors' => 'heroicon-o-map-pin',
        'Inventory Report' => 'heroicon-o-chart-bar',
        'Inventory Analytics' => 'heroicon-o-chart-pie',
        'Inventory Scanner' => 'heroicon-o-qr-code',
        'Quick Scan' => 'heroicon-o-qr-code',
        'Quick Add Stock' => 'heroicon-o-plus-circle',
        'Add Item' => 'heroicon-o-plus',
        'Transfer Stock' => 'heroicon-o-arrows-right-left',
        'Import a Sheet' => 'heroicon-o-arrow-up-tray',
        'Locations' => 'heroicon-o-map-pin',
        'Vendors' => 'heroicon-o-building-storefront',
        'Stock Count' => 'heroicon-o-clipboard-document-check',
        'Inventory Age' => 'heroicon-o-clock',
        // Payroll
        'Payroll Overview' => 'heroicon-o-wallet',
        'Pay Run History' => 'heroicon-o-banknotes',
        'Streamer Loans' => 'heroicon-o-credit-card',
        'Payment Structures' => 'heroicon-o-adjustments-horizontal',
        'Businesses' => 'heroicon-o-building-office-2',
        'Payroll Simulator' => 'heroicon-o-calculator',
        // Timekeeping
        'Timekeeping' => 'heroicon-o-clock',
        // Admin
        'Users' => 'heroicon-o-users',
        'Roles & Permissions' => 'heroicon-o-shield-check',
        'Activity Logs' => 'heroicon-o-document-magnifying-glass',
        'Notifications' => 'heroicon-o-bell',
        'Email Log' => 'heroicon-o-envelope',
        'Settings' => 'heroicon-o-cog-6-tooth',
        'Announcements' => 'heroicon-o-megaphone',
        // Owner tools
        'Owner Tools' => 'heroicon-o-wrench-screwdriver',
        'Import Status' => 'heroicon-o-arrow-down-tray',
        'Show Data Audit' => 'heroicon-o-clipboard-document-check',
        'Show Ingestion Logs' => 'heroicon-o-queue-list',
        'Whatnot Scraper' => 'heroicon-o-arrow-path',
    ];

    public static function for(array $link): string
    {
        return $link[3] ?? self::ICONS[$link[0]] ?? 'heroicon-o-document-text';
    }
}
