<?php

use Filament\Schemas\Schema;
use Liberu\Modules\Maintenance\Assets\Filament\Resources\AssetResource;
use Liberu\Modules\Maintenance\Commercial\Filament\Resources\CommercialResource;
use Liberu\Modules\Maintenance\Compliance\Filament\Resources\ComplianceResource;
use Liberu\Modules\Maintenance\Core\Filament\Resources\OrganizationResource;
use Liberu\Modules\Maintenance\Core\Filament\Resources\PriorityResource;
use Liberu\Modules\Maintenance\Core\Filament\Resources\ServiceSettingResource;
use Liberu\Modules\Maintenance\Core\Filament\Resources\StatusResource;
use Liberu\Modules\Maintenance\CustomersAndSites\Filament\Resources\CustomerResource;
use Liberu\Modules\Maintenance\CustomersAndSites\Filament\Resources\SiteResource;
use Liberu\Modules\Maintenance\Inspections\Filament\Resources\InspectionResource;
use Liberu\Modules\Maintenance\Inventory\Filament\Resources\StockItemResource;
use Liberu\Modules\Maintenance\LaborAndTime\Filament\Resources\TimeEntryResource;
use Liberu\Modules\Maintenance\Portals\Filament\Resources\PortalsResource;
use Liberu\Modules\Maintenance\PreventativeMaintenance\Filament\Resources\MaintenancePlanResource;
use Liberu\Modules\Maintenance\Procurement\Filament\Resources\PurchaseRequestResource;
use Liberu\Modules\Maintenance\Procurement\Filament\Resources\VendorContractResource;
use Liberu\Modules\Maintenance\Procurement\Filament\Resources\VendorEvaluationResource;
use Liberu\Modules\Maintenance\Reporting\Filament\Resources\ReportingResource;
use Liberu\Modules\Maintenance\Scheduling\Filament\Resources\ScheduleEntryResource;
use Liberu\Modules\Maintenance\WorkOrders\Filament\Resources\WorkOrderResource;

it('builds every maintenance module Filament resource form and page map', function () {
    $resources = [
        AssetResource::class,
        CommercialResource::class,
        ComplianceResource::class,
        OrganizationResource::class,
        PriorityResource::class,
        ServiceSettingResource::class,
        StatusResource::class,
        CustomerResource::class,
        SiteResource::class,
        InspectionResource::class,
        StockItemResource::class,
        TimeEntryResource::class,
        PortalsResource::class,
        MaintenancePlanResource::class,
        PurchaseRequestResource::class,
        VendorContractResource::class,
        VendorEvaluationResource::class,
        ReportingResource::class,
        ScheduleEntryResource::class,
        WorkOrderResource::class,
    ];

    foreach ($resources as $resource) {
        $schema = $resource::form(Schema::make());

        expect($schema->getComponents())->not->toBeEmpty()
            ->and($resource::getPages())->toHaveKeys(['index', 'create', 'edit']);
    }
});
