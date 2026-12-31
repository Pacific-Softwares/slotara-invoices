<?php

namespace Tests\Feature;

use App\Models\Provider;
use App\Models\Service;
use App\Models\SlotReservation;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Support\TenantContext;
use Filament\Facades\Filament;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\SlotaraInvoices\Filament\Pages\InvoiceSettingsPage;
use Modules\SlotaraInvoices\Filament\Resources\InvoiceResource;
use Modules\SlotaraInvoices\Filament\Resources\InvoiceResource\Pages\CreateInvoice;
use Modules\SlotaraInvoices\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use Modules\SlotaraInvoices\Models\Invoice;
use Modules\SlotaraInvoices\Models\InvoiceSettings;
use Pacific\Licentra\Modules\Laravel\ModuleLoader;
use Tests\TestCase;

/**
 * Runs inside Slotara:  php artisan test ../licentra/modules/slotara-invoices/tests/InvoicesModuleTest.php
 * The module is loaded in developer mode from a scratch folder (never your real modules-dev/).
 */
class InvoicesModuleTest extends TestCase
{
    use RefreshDatabase;

    private static string $root;

    private static array $env = [];

    public function createApplication()
    {
        self::$root = sys_get_temp_dir().'/slotara-invoices-test-'.getmypid();
        @mkdir(self::$root.'/modules-dev', 0777, true);
        @symlink(dirname(__DIR__), self::$root.'/modules-dev/slotara-invoices');
        self::$env = [
            'LICENTRA_MODULES_DEV' => 'true',
            'LICENTRA_MODULES_PATH' => self::$root.'/modules',
            'LICENTRA_MODULES_DEV_PATH' => self::$root.'/modules-dev',
            'LICENTRA_MODULES_PUBLIC_PATH' => self::$root.'/public-modules',
            'LICENTRA_MODULES_REGISTRY' => self::$root.'/licentra-modules.php',
        ];
        foreach (self::$env as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        return parent::createApplication();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('module:migrate', ['slug' => 'slotara-invoices']);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
        foreach (array_keys(self::$env) as $key) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        }
        putenv('LICENTRA_MODULES_DEV=false');
        $_ENV['LICENTRA_MODULES_DEV'] = $_SERVER['LICENTRA_MODULES_DEV'] = 'false';
        @unlink(self::$root.'/modules-dev/slotara-invoices');
        (new Filesystem)->deleteDirectory(self::$root);
    }

    private function business(string $currency = 'USD'): User
    {
        $plan = SubscriptionPlan::create(['name' => 'Pro', 'slug' => 'pro-'.uniqid(), 'is_active' => true]);
        $owner = User::forceCreate(['name' => 'Owner', 'email' => 'o'.uniqid().'@example.com', 'password' => bcrypt('password'), 'email_verified_at' => now()]);
        $tenant = Tenant::create(['name' => 'Clearpath Clinic', 'slug' => 'clearpath-'.uniqid(), 'status' => 'active', 'timezone' => 'UTC', 'currency' => $currency, 'owner_id' => $owner->id, 'plan_id' => $plan->id, 'address' => '1 Main St']);
        $owner->forceFill(['tenant_id' => $tenant->id])->save();

        return $owner->fresh();
    }

    private function booking(Tenant $tenant, array $attrs = []): SlotReservation
    {
        $service = Service::firstOrCreate(['tenant_id' => $tenant->id, 'name' => 'Checkup'], ['duration' => 30, 'price' => 50, 'status' => 'active']);
        $provider = Provider::firstOrCreate(['user_id' => $tenant->owner_id], ['tenant_id' => $tenant->id, 'status' => 'active']);

        return SlotReservation::create($attrs + [
            'tenant_id' => $tenant->id, 'service_id' => $service->id, 'provider_id' => $provider->id,
            'name' => 'Jordan Lee', 'email' => 'jordan@example.com', 'date' => now()->addDays(2)->toDateString(),
            'start_time' => '14:00:00', 'end_time' => '14:30:00', 'status' => 'confirmed', 'amount' => 50,
            'currency' => $tenant->currency, 'payment_status' => 'paid', 'cancellation_token' => (string) Str::uuid(),
        ]);
    }

    private function inPanel(User $user): void
    {
        Filament::setCurrentPanel(Filament::getPanel('tenant'));
        $this->actingAs($user);
        TenantContext::set($user->tenant);
    }

    public function test_module_loads_and_registers_its_panel_pages(): void
    {
        $this->assertTrue(app(ModuleLoader::class)->isLoaded('slotara-invoices'));
        $this->assertContains(InvoiceResource::class, Filament::getPanel('tenant')->getResources());
        $this->assertContains(InvoiceSettingsPage::class, Filament::getPanel('tenant')->getPages());
    }

    public function test_a_paid_booking_gets_a_paid_invoice_with_its_service_line(): void
    {
        $tenant = $this->business()->tenant;

        $booking = $this->booking($tenant);

        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame(Invoice::PAID, $invoice->status);
        $this->assertSame('INV-0001', $invoice->number);
        $this->assertSame('50.00', $invoice->total);
        $this->assertStringStartsWith('Checkup', $invoice->items->first()->description);
    }

    public function test_an_unpaid_booking_gets_a_sent_invoice_that_is_marked_paid_when_the_booking_is(): void
    {
        $tenant = $this->business()->tenant;
        InvoiceSettings::for($tenant->id)->update(['due_days' => 7]);

        $booking = $this->booking($tenant, ['payment_status' => 'pending']);
        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame(Invoice::SENT, $invoice->status);
        $this->assertTrue($invoice->due_date->isSameDay(today()->addDays(7)));

        $booking->update(['payment_status' => 'paid']);

        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);
    }

    public function test_tax_is_taken_out_of_the_booking_price_and_numbers_increase(): void
    {
        $tenant = $this->business()->tenant;
        InvoiceSettings::for($tenant->id)->update(['tax_rate' => 25, 'tax_label' => 'VAT', 'prefix' => 'CC-']);

        $first = $this->booking($tenant, ['amount' => 125]);
        $second = $this->booking($tenant, ['amount' => 125, 'email' => 'sam@example.com']);

        $a = Invoice::withoutGlobalScope('tenant')->where('booking_id', $first->id)->first();
        $b = Invoice::withoutGlobalScope('tenant')->where('booking_id', $second->id)->first();
        $this->assertSame(['CC-0001', 'CC-0002'], [$a->number, $b->number]);
        $this->assertSame(['100.00', '25.00', '125.00'], [$a->subtotal, $a->tax_total, $a->total]);
    }

    public function test_businesses_can_turn_automatic_invoices_off(): void
    {
        $tenant = $this->business()->tenant;
        InvoiceSettings::for($tenant->id)->update(['auto_from_bookings' => false]);

        $booking = $this->booking($tenant);

        $this->assertFalse(Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->exists());
    }

    public function test_a_business_sees_only_its_own_invoices(): void
    {
        $this->booking($this->business()->tenant, ['name' => 'Someone Else']);
        $owner = $this->business();
        $this->booking($owner->tenant, ['name' => 'My Customer']);
        $this->inPanel($owner);

        Livewire::test(ListInvoices::class)
            ->assertOk()
            ->assertSee('My Customer')
            ->assertDontSee('Someone Else');
    }

    public function test_creating_an_invoice_by_hand_totals_the_items(): void
    {
        $owner = $this->business();
        $this->inPanel($owner);

        Livewire::test(CreateInvoice::class)
            ->fillForm([
                'customer_name' => 'Acme Ltd',
                'customer_email' => 'billing@acme.test',
                'issue_date' => today()->toDateString(),
                'due_date' => today()->addDays(14)->toDateString(),
                'status' => Invoice::SENT,
                'currency' => 'USD',
                'tax_label' => 'Tax',
                'tax_rate' => 10,
                'items' => [
                    ['description' => 'Consultation', 'quantity' => 2, 'unit_price' => 40],
                    ['description' => 'Report', 'quantity' => 1, 'unit_price' => 20],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $invoice = Invoice::where('customer_name', 'Acme Ltd')->firstOrFail();
        $this->assertSame($owner->tenant_id, $invoice->tenant_id);
        $this->assertSame(['100.00', '10.00', '110.00'], [$invoice->subtotal, $invoice->tax_total, $invoice->total]);
    }

    public function test_the_customer_link_shows_a_print_ready_invoice(): void
    {
        $tenant = $this->business()->tenant;
        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $this->booking($tenant)->id)->first();

        $this->get($invoice->publicUrl())
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee($invoice->number)
            ->assertSee('Jordan Lee')
            ->assertSee('Print / Save as PDF');
    }

    public function test_a_guessed_link_finds_nothing(): void
    {
        $this->get('/invoices/view/'.str_repeat('a', 40))->assertNotFound();
        $this->get('/invoices/view/short')->assertNotFound();
    }

    public function test_links_sent_before_the_new_address_still_work(): void
    {
        $token = str_repeat('a', 40);

        $this->get('/slotara-invoices/view/'.$token)->assertRedirect('/invoices/view/'.$token)->assertStatus(301);
    }

    public function test_settings_page_saves_and_shows_the_next_number(): void
    {
        $owner = $this->business();
        $this->inPanel($owner);

        Livewire::test(InvoiceSettingsPage::class)
            ->assertSee('INV-0001')
            ->fillForm(['business_name' => 'Clearpath', 'prefix' => '2026-', 'tax_label' => 'GST', 'tax_rate' => 18, 'due_days' => 30, 'auto_from_bookings' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('2026-0001', InvoiceSettings::for($owner->tenant_id)->nextNumberPreview());
    }

    public function test_the_edit_page_marks_an_invoice_paid(): void
    {
        $owner = $this->business();
        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $this->booking($owner->tenant, ['payment_status' => 'pending'])->id)->first();
        $this->inPanel($owner);

        Livewire::test(\Modules\SlotaraInvoices\Filament\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $invoice->getRouteKey()])
            ->assertOk()
            ->assertSee($invoice->number)
            ->callAction('markPaid')
            ->assertHasNoActionErrors();

        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);
        $this->assertNotNull($invoice->fresh()->paid_at);
    }

    public function test_marking_an_invoice_paid_marks_its_booking_paid_without_resending_emails(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->business();
        $booking = $this->booking($owner->tenant, ['payment_status' => 'pending']);
        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->first();
        $this->inPanel($owner);

        Livewire::test(\Modules\SlotaraInvoices\Filament\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $invoice->getRouteKey()])
            ->callAction('markPaid')
            ->assertHasNoActionErrors();

        $booking->refresh();
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame($invoice->number, $booking->payment_reference);
        $this->assertNotNull($booking->paid_at);
        \Illuminate\Support\Facades\Queue::assertNotPushed(\App\Jobs\SendBookingConfirmationEmail::class);
    }

    public function test_saving_an_invoice_as_paid_from_the_form_marks_its_booking_paid(): void
    {
        $tenant = $this->business()->tenant;
        $booking = $this->booking($tenant, ['payment_status' => 'pending']);
        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->first();

        $invoice->update(['status' => Invoice::PAID]);

        $this->assertSame('paid', $booking->fresh()->payment_status);
    }

    /** What Slotara's Reschedule action does: cancel as "Rescheduled", then book the new time. */
    private function reschedule(SlotReservation $booking, string $date, string $start): SlotReservation
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($booking, $date, $start) {
            $booking->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_reason' => 'Rescheduled']);

            return SlotReservation::create(collect($booking->getAttributes())
                ->except(['id', 'created_at', 'updated_at', 'cancelled_at', 'cancellation_reason', 'cancellation_token'])
                ->merge(['status' => 'confirmed', 'date' => $date, 'start_time' => $start, 'cancellation_token' => (string) Str::uuid()])
                ->all());
        });
    }

    public function test_a_rescheduled_booking_keeps_its_invoice_instead_of_getting_a_second_one(): void
    {
        $tenant = $this->business()->tenant;
        $booking = $this->booking($tenant, ['payment_status' => 'pending']);
        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->firstOrFail();

        $newDate = now()->addDays(9)->toDateString();
        $moved = $this->reschedule($booking, $newDate, '16:00:00');

        $this->assertSame(1, Invoice::withoutGlobalScope('tenant')->count());
        $invoice->refresh();
        $this->assertSame($moved->id, $invoice->booking_id);
        $this->assertSame('INV-0001', $invoice->number);
        $this->assertStringContainsString(\Illuminate\Support\Carbon::parse($newDate)->format('M j, Y').' 16:00', $invoice->items->first()->description);

        // Paying the new booking still settles the same invoice.
        $moved->update(['payment_status' => 'paid']);
        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);
    }

    public function test_the_admin_reschedule_action_moves_the_invoice(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $owner = $this->business();
        $owner->assignRole('tenant_owner');
        $tenant = $owner->tenant;
        $days = collect(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'])
            ->mapWithKeys(fn ($d) => [$d => ['enabled' => true, 'start' => '09:00', 'end' => '18:00']])->all();
        \App\Models\Setting::set("tenant_{$tenant->id}_availability", json_encode($days));
        \App\Models\Setting::set("tenant_{$tenant->id}_default_duration", '30');
        $booking = $this->booking($tenant, ['payment_status' => 'pending']);
        $this->inPanel($owner);

        $newDate = now()->addDays(9)->toDateString();
        Livewire::test(\App\Filament\Tenant\Resources\BookingResource\Pages\ListBookings::class)
            ->callTableAction('reschedule', $booking, ['new_date' => $newDate, 'new_slot' => '16:00|16:30'])
            ->assertHasNoTableActionErrors();

        $new = SlotReservation::withoutGlobalScope('tenant')->whereDate('date', $newDate)->firstOrFail();
        $this->assertSame(1, Invoice::withoutGlobalScope('tenant')->count());
        $this->assertSame($new->id, Invoice::withoutGlobalScope('tenant')->first()->booking_id);
    }

    public function test_a_line_the_business_edited_is_left_alone_on_reschedule(): void
    {
        $tenant = $this->business()->tenant;
        $booking = $this->booking($tenant);
        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->firstOrFail();
        $invoice->items->first()->update(['description' => 'Deep-tissue massage, 60 min']);

        $this->reschedule($booking, now()->addDays(9)->toDateString(), '16:00:00');

        $this->assertSame('Deep-tissue massage, 60 min', $invoice->fresh()->items->first()->description);
    }

    public function test_a_new_booking_after_an_ordinary_cancellation_gets_its_own_invoice(): void
    {
        $tenant = $this->business()->tenant;
        $booking = $this->booking($tenant);
        $booking->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_reason' => 'Client cancelled']);

        $this->booking($tenant, ['date' => now()->addDays(9)->toDateString()]);

        $this->assertSame(2, Invoice::withoutGlobalScope('tenant')->count());
    }

    public function test_cancelling_an_unpaid_booking_voids_its_invoice_and_reactivating_reopens_it(): void
    {
        $tenant = $this->business()->tenant;
        $booking = $this->booking($tenant, ['payment_status' => 'pending']);
        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->firstOrFail();

        $booking->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancellation_reason' => 'Client cancelled']);
        $this->assertSame(Invoice::VOID, $invoice->fresh()->status);

        $booking->update(['status' => 'confirmed', 'cancelled_at' => null, 'cancellation_reason' => null]);
        $this->assertSame(Invoice::SENT, $invoice->fresh()->status);
    }

    public function test_cancelling_a_paid_booking_keeps_its_paid_invoice(): void
    {
        $tenant = $this->business()->tenant;
        $booking = $this->booking($tenant);

        $booking->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        $this->assertSame(Invoice::PAID, Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->value('status'));
    }

    public function test_an_abandoned_checkout_voids_the_invoice_and_a_late_payment_marks_it_paid(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $tenant = $this->business()->tenant;
        $booking = $this->booking($tenant, ['payment_status' => 'pending', 'checkout_session_id' => 'cs_1']);
        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->firstOrFail();
        $payments = app(\App\Services\BookingPaymentService::class);

        $payments->releaseUnpaid($booking);
        $this->assertSame(Invoice::VOID, $invoice->fresh()->status);

        // The slot is gone by the time the payment lands: booking stays cancelled, invoice records the payment.
        $this->booking($tenant, ['email' => 'someone@else.com', 'checkout_session_id' => null]);
        $payments->markPaid($booking->fresh(), 'stripe', 'pi_1');

        $this->assertSame('cancelled', $booking->fresh()->status);
        $this->assertSame(Invoice::PAID, $invoice->fresh()->status);
        $this->assertSame(1, Invoice::withoutGlobalScope('tenant')->where('booking_id', $booking->id)->count());
    }

    public function test_another_business_cannot_open_an_invoice_in_its_panel(): void
    {
        $owner = $this->business();
        $invoice = Invoice::withoutGlobalScope('tenant')->where('booking_id', $this->booking($owner->tenant)->id)->first();
        $open = fn () => Livewire::test(\Modules\SlotaraInvoices\Filament\Resources\InvoiceResource\Pages\EditInvoice::class, ['record' => $invoice->getRouteKey()]);

        $this->inPanel($owner);
        $open()->assertOk();

        $this->inPanel($this->business());
        $open()->assertNotFound();
    }
}
