<?php

namespace App\Providers;

use App\Events\QueueTicketCalled;
use App\Events\QueueTicketIssued;
use App\Events\QueueTicketStatusChanged;
use App\Events\VisitCalled;
use App\Listeners\BroadcastQueueDisplayUpdate;
use App\Models\ApprovalFlow;
use App\Models\PharmacyManufacturer;
use App\Models\PharmacyReference;
use App\Models\ApprovalRequest;
use App\Models\ClinicalReference;
use App\Models\ClinicService;
use App\Models\DrugPrice;
use App\Models\DrugProduct;
use App\Models\Icd10Code;
use App\Models\LabCategory;
use App\Models\LabPackage;
use App\Models\LabSpecimen;
use App\Models\LabTest;
use App\Models\Poli;
use App\Models\Procedure;
use App\Models\RadiologyExam;
use App\Models\RadiologyReference;
use App\Models\ServiceLocation;
use App\Models\User;
use App\Policies\ApprovalFlowPolicy;
use App\Policies\ApprovalRequestPolicy;
use App\Policies\LokasiPelayananPolicy;
use App\Policies\FarmasiMasterPolicy;
use App\Policies\MasterKlinisPolicy;
use App\Policies\MasterLayananPolicy;
use App\Policies\ProdukObatPolicy;
use App\Policies\RadiologyMasterPolicy;
use App\Policies\TarifObatPolicy;
use App\Policies\UnitPoliPolicy;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('access-admin', fn (User $user): bool => $user->role->canAccessAdmin());

        Gate::define('access-operator', fn (User $user): bool => $user->role->canAccessOperator());

        // Nama policy ini tidak mengikuti konvensi <Model>Policy, jadi tidak ditemukan otomatis.
        Gate::policy(DrugPrice::class, TarifObatPolicy::class);
        Gate::policy(DrugProduct::class, ProdukObatPolicy::class);
        Gate::policy(ServiceLocation::class, LokasiPelayananPolicy::class);
        Gate::policy(Poli::class, UnitPoliPolicy::class);
        Gate::policy(ApprovalRequest::class, ApprovalRequestPolicy::class);
        Gate::policy(ApprovalFlow::class, ApprovalFlowPolicy::class);
        Gate::policy(RadiologyExam::class, RadiologyMasterPolicy::class);
        Gate::policy(RadiologyReference::class, RadiologyMasterPolicy::class);
        Gate::policy(Icd10Code::class, MasterKlinisPolicy::class);
        Gate::policy(ClinicalReference::class, MasterKlinisPolicy::class);
        Gate::policy(Procedure::class, MasterKlinisPolicy::class);
        foreach ([LabTest::class, LabCategory::class, LabSpecimen::class, LabPackage::class] as $lab) {
            Gate::policy($lab, MasterKlinisPolicy::class);
        }
        Gate::policy(ClinicService::class, MasterLayananPolicy::class);
        // Master Data Farmasi: endpoint /master-farmasi/* (termasuk produk & tarif) diotorisasi lewat policy ini.
        Gate::policy(PharmacyReference::class, FarmasiMasterPolicy::class);
        Gate::policy(PharmacyManufacturer::class, FarmasiMasterPolicy::class);

        Event::listen([
            QueueTicketIssued::class,
            QueueTicketCalled::class,
            QueueTicketStatusChanged::class,
            VisitCalled::class,
        ], BroadcastQueueDisplayUpdate::class);
    }
}
