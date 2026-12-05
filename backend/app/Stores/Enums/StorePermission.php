<?php

namespace App\Stores\Enums;

/** What a store role may do in the seller app and panel (checked on every request). */
enum StorePermission: string
{
    case ViewOrders = 'view_orders';
    /** Accept a new order: starts new trade, so owners and managers only. */
    case AcceptOrders = 'accept_orders';
    /** Picking and packing steps of an accepted order. */
    case FulfilOrders = 'fulfil_orders';
    /** Listings, price, stock, barcode submissions and QC follow-up. */
    case ManageCatalog = 'manage_catalog';
    /** Temporary open/close of the store. */
    case ToggleStore = 'toggle_store';
    case ViewReports = 'view_reports';
    case ManageStaff = 'manage_staff';
    /** The merchant's own riders, shared by all its stores. */
    case ManageRiders = 'manage_riders';
    case ManageStores = 'manage_stores';
    /** KYC, bank details, payouts and statements. */
    case ManageFinance = 'manage_finance';
}
