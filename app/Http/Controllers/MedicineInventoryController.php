<?php

namespace App\Http\Controllers;

use App\Models\Medicine;
use App\Models\MedicineReceipt;
use App\Models\RxConcept;
use App\Support\MedicineBatches;
use App\Support\MedicineCatalogue;
use App\Support\MedicineUsage;
use App\Support\RxNormService;
use App\Support\SchemaCache;
use App\Support\SchoolClock;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class MedicineInventoryController extends Controller
{
    public function create(Request $request): View|RedirectResponse
    {
        if ($redirect = $this->requireStockWriter($request)) {
            return $redirect;
        }

        return view('dashboard.medicine-create', [
            'stockedNames' => $this->stockedNames($request->session()->get('active_institution_id')),
        ]);
    }

    public function index(Request $request): View|RedirectResponse
    {
        if ($redirect = $this->requireClinicRole($request)) {
            return $redirect;
        }

        $institutionId = $request->session()->get('active_institution_id');
        $q = Medicine::query()->when(RxNormService::supported(), fn ($query) => $query->with('rxConcept'));
        if ($institutionId) {
            $q->where('institution_id', $institutionId);
        }
        $medicines = $q->orderBy('name')->get();
        $lowStockCount = $medicines
            ->filter(fn (Medicine $medicine) => $medicine->stock_quantity < $medicine->minimum_threshold)
            ->count();

        // Each item's lots — which one is dispensed next and how much of the
        // stock is past its date — read for the whole page in one query
        // (App\Support\MedicineBatches).
        $today = now()->startOfDay();
        $shelves = collect(MedicineBatches::shelves($medicines))
            ->map(fn (array $lots) => MedicineBatches::summary($lots, $today));

        // Expiry, judged off the lots on hand. An item with no stock is not
        // counted — an empty shelf cannot expire. Expired counts every item
        // holding stock past its date, even beside good stock, because that
        // stock has to come off the shelf; expiring counts the items whose next
        // lot to be dispensed is inside the warning window.
        $warnBy = $today->copy()->addDays(Medicine::EXPIRY_WARNING_DAYS);
        $expiredCount = $shelves->filter(fn (array $shelf) => $shelf['expired'] > 0)->count();
        $expiringCount = $shelves->filter(fn (array $shelf) => $shelf['next'] !== null
            && $shelf['next']['expiry'] !== null
            && $shelf['next']['expiry']->lte($warnBy))->count();

        // The panel reads one item at a time: the one the reader picked, else
        // the one nearest to running out.
        $forecastMedicine = $this->resolveForecastMedicine($medicines, $request->query('forecast'));

        return view('dashboard.medicine-inventory', [
            'medicines' => $medicines,
            // Read off the list already fetched: no second query.
            'stockedNames' => $medicines
                ->map(fn (Medicine $medicine): string => MedicineCatalogue::comparableName((string) $medicine->name))
                ->values()
                ->all(),
            'stats' => [
                'total' => $medicines->count(),
                'low' => $lowStockCount,
                'good' => $medicines->count() - $lowStockCount,
                'expired' => $expiredCount,
                'expiring' => $expiringCount,
            ],
            'expiry_warning_days' => Medicine::EXPIRY_WARNING_DAYS,
            'supports_expiry' => Medicine::supportsExpiry(),
            'shelves' => $shelves,
            'supports_batches' => MedicineBatches::supported(),
            'supports_receipts' => SchemaCache::hasTable('medicine_receipts'),
            'supports_rxnorm' => RxNormService::supported(),
            // Reading the shelf and changing it are two rights; the page
            // draws the write controls only for the second one.
            'may_write_stock' => self::mayWriteStock($request->session()->get('active_role')),
            // Usage per medicine for the Current Inventory table — one query
            // for the page, keyed by medicine id.
            'usage' => $medicines->mapWithKeys(fn (Medicine $m): array => [
                $m->id => MedicineUsage::summaryFor((int) $m->id, $institutionId),
            ]),
            'usage_months' => MedicineUsage::MONTHS,
            'prediction' => $this->forecast($forecastMedicine, $institutionId),
        ]);
    }

    /**
     * The reorder forecast for one item.
     *
     * With dispensing on record the target is the recent rate plus a 20%
     * safety buffer, never below the item's own reorder line. With none there
     * is no rate to forecast from, but there is still a reorder line: an item
     * below it needs at least the difference, and the panel says so rather
     * than printing an em dash beside a Low Stock badge.
     *
     * @return array<string, mixed>
     */
    private function forecast(?Medicine $medicine, mixed $institutionId): array
    {
        $stock = (int) ($medicine?->stock_quantity ?? 0);
        $minimumThreshold = (int) ($medicine?->minimum_threshold ?? 0);

        // Real consumption, read from the dispensing log. This used to be a
        // generator that invented six months of "seasonal" figures from a
        // hash of the medicine's name — a reorder quantity computed from
        // numbers nobody dispensed is worse than none, because it looks
        // like evidence. See App\Support\MedicineUsage.
        $monthlyUsage = $medicine
            ? MedicineUsage::monthlyFor((int) $medicine->id, $institutionId)
            : [];

        $usageSummary = $medicine
            ? MedicineUsage::summaryFor((int) $medicine->id, $institutionId)
            : ['this_month' => 0, 'average' => 0.0, 'total' => 0, 'months_of_history' => 0];

        // No dispensing on record means no rate. A target invented from an
        // empty log would be the same mistake in a different shape, so the
        // only target without history is the reorder line itself.
        $hasHistory = $usageSummary['months_of_history'] > 0;

        $recent = collect($monthlyUsage)->slice(-3)->pluck('used');
        $recentAverage = $recent->isEmpty() ? 0.0 : (float) $recent->avg();

        $target = $hasHistory
            ? max($minimumThreshold, (int) ceil($recentAverage * 1.2))
            : $minimumThreshold;

        $peak = collect($monthlyUsage)->sortByDesc('used')->first();

        return [
            'medicine_id' => $medicine?->id,
            'medicine_name' => $medicine?->name ?? 'Paracetamol',
            'has_history' => $hasHistory,
            'peak_month' => $peak['label'] ?? null,
            'average' => $usageSummary['average'],
            'this_month' => $usageSummary['this_month'],
            'months_of_cover' => $medicine
                ? MedicineUsage::monthsOfCover($medicine, $institutionId)
                : null,
            'unit' => $medicine?->unit ?? 'doses',
            'current_stock' => $stock,
            'minimum_threshold' => $minimumThreshold,
            'next_month' => SchoolClock::now()->addMonthNoOverflow()->format('F'),
            'recommended_doses' => $target,
            'recommended_order' => max(0, $target - $stock),
            'monthly_usage' => $monthlyUsage,
            'max_usage' => (int) ($peak['used'] ?? 0),
        ];
    }

    /**
     * The item this school already stocks under a name, compared without
     * regard to case, spacing or punctuation — or null.
     */
    private function stockedAs(mixed $institutionId, string $name, string $genericName = ''): ?Medicine
    {
        $wanted = MedicineCatalogue::comparableName($name);
        if ($wanted === '') {
            return null;
        }

        // The same item under another name counts too (testers' report #15):
        // the same generic, at the same strength, in the same form — "Biogesic
        // 500mg tablet" beside "Paracetamol 500mg tablet".
        $generic = MedicineCatalogue::comparableName($genericName !== '' ? $genericName : MedicineCatalogue::impliedGeneric($name));
        $strengthForm = MedicineCatalogue::strengthAndForm($name);

        return Medicine::query()
            ->when($institutionId, fn ($query) => $query->where('institution_id', $institutionId))
            ->get(['id', 'name', 'generic_name'])
            ->first(function (Medicine $medicine) use ($wanted, $generic, $strengthForm): bool {
                if (MedicineCatalogue::comparableName((string) $medicine->name) === $wanted) {
                    return true;
                }

                $theirs = MedicineCatalogue::comparableName((string) ($medicine->generic_name ?: MedicineCatalogue::impliedGeneric((string) $medicine->name)));

                return $generic !== '' && $strengthForm !== ''
                    && $theirs === $generic
                    && MedicineCatalogue::strengthAndForm((string) $medicine->name) === $strengthForm;
            });
    }

    /** What Add Medicine says of an item already on the shelf (testers' report #15). */
    public static function alreadyStocked(Medicine $existing): string
    {
        return 'This medicine is already in the inventory ('.$existing->name.'). Use Receive Stock to add quantity.';
    }

    /**
     * The names this school already stocks, as the Add Medicine form compares
     * them, so a catalogue item already on the shelf is not offered again.
     *
     * @return list<string>
     */
    private function stockedNames(mixed $institutionId): array
    {
        return Medicine::query()
            ->when($institutionId, fn ($query) => $query->where('institution_id', $institutionId))
            ->pluck('name')
            ->map(fn ($name): string => MedicineCatalogue::comparableName((string) $name))
            ->values()
            ->all();
    }

    /**
     * The item the forecast panel reads: the one asked for, if it is on this
     * school's list, else the one nearest to running out against its own
     * reorder line.
     */
    private function resolveForecastMedicine($medicines, mixed $requested = null): ?Medicine
    {
        if ($medicines->isEmpty()) {
            return null;
        }

        if (is_scalar($requested) && ctype_digit((string) $requested)) {
            $chosen = $medicines->firstWhere('id', (int) $requested);

            if ($chosen !== null) {
                return $chosen;
            }
        }

        return $medicines
            ->sortBy(function (Medicine $medicine): float {
                $minimum = max(1, (int) $medicine->minimum_threshold);

                return (float) $medicine->stock_quantity / $minimum;
            })
            ->first();
    }

    public function store(Request $request): RedirectResponse
    {
        if ($redirect = $this->requireStockWriter($request)) {
            return $redirect;
        }

        // Each of these is read before the full validation below, so each is
        // first made sure to be one piece of text.
        $request->validate([
            'catalogue_name' => ['nullable', 'string', 'max:255'],
            'custom_name' => ['nullable', 'string', 'max:255'],
            'item_type' => ['nullable', 'string', 'max:20'],
            'generic_name' => ['nullable', 'string', 'max:255'],
        ]);

        // The name comes from the DepEd catalogue, or is typed as an
        // explicit off-list entry with a reason — see App\Support\MedicineCatalogue.
        $resolved = MedicineCatalogue::resolve(
            $request->input('catalogue_name'),
            $request->input('custom_name'),
        );

        $request->merge(['name' => $resolved['name']]);

        // An item this school already stocks is added to through Receive
        // Stock, never created twice: two rows for one medicine split its
        // stock, its usage and its forecast in half. Compared without regard to
        // case, spacing or punctuation, so a retyped name is caught too.
        // A supply is not a drug, so there is no generic name to ask RxNorm
        // for. The type the nurse chose (testers' report #16); a form that
        // does not send one is read off the name, as before.
        $postedType = (string) $request->input('item_type', '');
        $isSupply = in_array($postedType, [Medicine::TYPE_MEDICINE, Medicine::TYPE_SUPPLY], true)
            ? $postedType === Medicine::TYPE_SUPPLY
            : MedicineCatalogue::isSupply($resolved['name']);

        $institutionId = $request->session()->get('active_institution_id');
        $existing = $this->stockedAs(
            $institutionId,
            $resolved['name'],
            $isSupply ? '' : trim((string) $request->input('generic_name', '')),
        );

        if ($existing !== null) {
            $request->session()->flash('duplicate_medicine_id', $existing->id);
        }

        $validated = $request->validate([
            'name' => [
                'bail', 'required', 'string', 'max:255',
                function (string $attribute, mixed $value, \Closure $fail) use ($existing): void {
                    if ($existing !== null) {
                        $fail(self::alreadyStocked($existing));
                    }
                },
                'unique:medicines,name',
            ],
            'item_type' => ['nullable', 'in:'.Medicine::TYPE_MEDICINE.','.Medicine::TYPE_SUPPLY],
            // A reason is required only when the medicine is off the list.
            // Refusing an off-list entry outright would not stop the practice,
            // it would only stop the stock record being true.
            'off_catalogue_reason' => [
                $resolved['off_catalogue'] ? 'required' : 'nullable',
                'string', 'max:255',
            ],
            'stock_quantity' => ['required', 'integer', 'min:0'],
            'minimum_threshold' => ['required', 'integer', 'min:0'],
            'unit' => ['required', 'string', 'max:20'],
            // The earliest expiry of the stock being entered. Optional: an
            // item created with no stock has nothing to expire.
            'expiry_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
            // What RxNorm is asked for (App\Support\RxNormService): the
            // generic, since a brand name is not in it. A supply has none.
            ...(RxNormService::supported() && ! $isSupply ? ['generic_name' => RxNormService::nameRules()] : []),
        ]);

        if (! Medicine::supportsExpiry()) {
            unset($validated['expiry_date']);
        }

        $genericName = $isSupply ? '' : trim((string) ($validated['generic_name'] ?? ''));
        unset($validated['generic_name'], $validated['item_type']);

        if (Medicine::supportsItemType()) {
            $validated['item_type'] = $isSupply ? Medicine::TYPE_SUPPLY : Medicine::TYPE_MEDICINE;
        }

        // The stock an item is created with is its first lot, at the date
        // typed for it, so the shelf can say which box goes first from the
        // first dispense on.
        $medicine = DB::transaction(function () use ($validated, $resolved, $institutionId): Medicine {
            $medicine = Medicine::create([
                ...$validated,
                'off_catalogue' => $resolved['off_catalogue'],
                'institution_id' => $institutionId,
            ]);

            if (MedicineBatches::supported()) {
                MedicineBatches::open($medicine, $validated['expiry_date'] ?? null);
            }

            return $medicine;
        });

        // Looked up after the item is saved, never inside the transaction: a
        // slow or failed lookup marks it unverified and loses nothing.
        if ($genericName === '') {
            return redirect()
                ->route('dashboard.medicine-inventory')
                ->with('success', 'Medicine added to inventory.');
        }

        return $this->linkRxNorm($medicine, $genericName, app(RxNormService::class)->lookup($genericName), 'Medicine added to inventory.');
    }

    /**
     * Set or correct the generic name an item is looked up by, or choose one
     * of the candidates a lookup offered (flow A, for an item already on the
     * shelf). Stock writers only, scoped to the school.
     */
    public function rxnorm(Request $request, Medicine $medicine, RxNormService $rx): RedirectResponse
    {
        if ($redirect = $this->requireStockWriter($request)) {
            return $redirect;
        }

        $institutionId = $request->session()->get('active_institution_id');

        if ($institutionId && (int) $medicine->institution_id !== (int) $institutionId) {
            abort(404);
        }

        if (! RxNormService::supported()) {
            return redirect()
                ->route('dashboard.medicine-inventory')
                ->with('error', 'The allergy check is not available until the database has been updated.');
        }

        if ($medicine->isSupply()) {
            return redirect()
                ->route('dashboard.medicine-inventory')
                ->with('error', $medicine->name.' is a supply, not a medicine, so it has no generic name to check.');
        }

        $validated = $request->validateWithBag('rxnorm', [
            'generic_name' => RxNormService::nameRules(),
            'rxcui' => ['nullable', 'regex:/^\d{1,12}$/'],
        ]);

        $genericName = trim($validated['generic_name']);
        $result = ! empty($validated['rxcui'])
            ? $rx->choose($genericName, $validated['rxcui'])
            : $rx->lookup($genericName);

        return $this->linkRxNorm($medicine, $genericName, $result);
    }

    /**
     * Keep a lookup's answer on the item and say what it was. Candidates
     * reopen the inventory's RxNorm dialog for the nurse to choose from.
     *
     * @param  array{status: string, concept: ?RxConcept, candidates: list<array{rxcui: string, name: string}>}  $result
     */
    private function linkRxNorm(Medicine $medicine, string $genericName, array $result, ?string $saved = null): RedirectResponse
    {
        $medicine->applyRxNorm($genericName, $result);

        $redirect = redirect()->route('dashboard.medicine-inventory');

        if ($result['status'] === RxNormService::MATCHED) {
            return $redirect->with('success', trim(($saved ?? '').' '.$medicine->name.' matched in RxNorm as '.$result['concept']->name.'.'));
        }

        if ($saved !== null) {
            $redirect->with('success', $saved);
        }

        return match ($result['status']) {
            RxNormService::CANDIDATES => $redirect->with('rx_pick', [
                'medicine_id' => $medicine->id,
                'generic_name' => $genericName,
                'candidates' => $result['candidates'],
            ]),
            RxNormService::NOT_FOUND => $redirect->with('error', 'RxNorm has no match for "'.$genericName.'". Check the spelling or use the generic name.'),
            default => $redirect->with('error', 'Allergy check unavailable; saved without verification.'),
        };
    }

    /**
     * A delivery: stock comes in.
     *
     * The logbook's other column. Until this existed a level could only be
     * typed at creation and drawn down by consultations, so the first box to
     * arrive put the record out of step with the shelf. The receipt row and
     * the increment are written in one transaction, holding the medicine row
     * locked exactly as a dispense does, so a delivery and an issue landing
     * together cannot both read the same level.
     *
     * The item's expiry becomes the earliest date on hand: a fresh delivery
     * onto an empty shelf sets it, a delivery onto existing stock keeps the
     * sooner of the two — the older box is used first and is still the one
     * the item is judged by.
     */
    public function receive(Request $request, Medicine $medicine): RedirectResponse
    {
        if ($redirect = $this->requireStockWriter($request)) {
            return $redirect;
        }

        $institutionId = $request->session()->get('active_institution_id');

        // Re-scoped to the school: an id off the wire decides nothing.
        if ($institutionId && (int) $medicine->institution_id !== (int) $institutionId) {
            abort(404);
        }

        if (! SchemaCache::hasTable('medicine_receipts') || ! Medicine::supportsExpiry()) {
            return redirect()
                ->route('dashboard.medicine-inventory')
                ->with('error', 'Receiving stock is not available until the database has been updated.');
        }

        $validated = $request->validate([
            'quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            // Already-expired stock has no business on the shelf; refusing it
            // here is what keeps the count a count of usable medicine.
            'expiry_date' => ['nullable', 'date', 'after:'.SchoolClock::today()],
            'received_at' => ['nullable', 'date', 'before_or_equal:'.SchoolClock::today()],
            'source' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($request, $medicine, $validated, $institutionId): void {
            $locked = Medicine::query()->lockForUpdate()->findOrFail($medicine->id);

            $newExpiry = ! empty($validated['expiry_date'])
                ? Carbon::parse($validated['expiry_date'])->startOfDay()
                : null;

            $current = $locked->expiry_date?->copy()->startOfDay();

            // Nothing on the shelf, or a date already past: the delivery's
            // date is the shelf's date. Otherwise the earlier of the two.
            // (A database without lots only; with them the date is read off
            // the lots below.)
            $shelfEmpty = (int) $locked->stock_quantity === 0
                || ($current !== null && $current->lte(now()->startOfDay()));

            $expiry = match (true) {
                $newExpiry === null => $shelfEmpty ? null : $current,
                $shelfEmpty, $current === null => $newExpiry,
                default => $newExpiry->lt($current) ? $newExpiry : $current,
            };

            $receipt = MedicineReceipt::create([
                'institution_id' => $institutionId,
                'medicine_id' => $locked->id,
                'quantity' => (int) $validated['quantity'],
                'expiry_date' => $newExpiry?->toDateString(),
                'received_at' => ! empty($validated['received_at'])
                    ? Carbon::parse($validated['received_at'])->toDateString()
                    : now()->toDateString(),
                'source' => $validated['source'] ?? null,
                'notes' => $validated['notes'] ?? null,
                // Attribution is the app's, not the form's.
                'received_by_name' => (string) $request->session()->get('active_name', ''),
                'received_by_role' => (string) $request->session()->get('active_role', ''),
            ]);

            // The delivery is a lot of its own, added to the shelf as it stood
            // before the stock is raised.
            if (MedicineBatches::supported()) {
                MedicineBatches::receive($locked, $receipt);
            }

            $locked->stock_quantity = (int) $locked->stock_quantity + (int) $validated['quantity'];

            if (MedicineBatches::supported()) {
                MedicineBatches::refreshExpiry($locked);
            } else {
                $locked->expiry_date = $expiry?->toDateString();
            }

            $locked->save();
        });

        return redirect()
            ->route('dashboard.medicine-inventory')
            ->with('success', 'Received '.(int) $validated['quantity'].' '.$medicine->unit.' of '.$medicine->name.'.');
    }

    /**
     * Expired stock off the shelf.
     *
     * Dispensing never takes a lot past its date (App\Support\MedicineBatches),
     * so expired stock is still counted — it is physically there — until
     * somebody takes it away. This is that step: every expired lot of the item
     * goes to zero, what was removed is kept on the lot with who removed it and
     * when, and the stock falls by the same amount, in one transaction with the
     * medicine row locked. Nothing usable is touched.
     */
    public function disposeExpired(Request $request, Medicine $medicine): RedirectResponse
    {
        if ($redirect = $this->requireStockWriter($request)) {
            return $redirect;
        }

        $institutionId = $request->session()->get('active_institution_id');

        // Re-scoped to the school: an id off the wire decides nothing.
        if ($institutionId && (int) $medicine->institution_id !== (int) $institutionId) {
            abort(404);
        }

        if (! MedicineBatches::supported()) {
            return redirect()
                ->route('dashboard.medicine-inventory')
                ->with('error', 'Removing expired stock is not available until the database has been updated.');
        }

        $removed = DB::transaction(function () use ($request, $medicine): int {
            $locked = Medicine::query()->lockForUpdate()->findOrFail($medicine->id);

            $removed = MedicineBatches::disposeExpired(
                $locked,
                (string) $request->session()->get('active_name', ''),
                (string) $request->session()->get('active_role', ''),
            );

            if ($removed > 0) {
                $locked->stock_quantity = max(0, (int) $locked->stock_quantity - $removed);
                MedicineBatches::refreshExpiry($locked);
                $locked->save();
            }

            return $removed;
        });

        if ($removed === 0) {
            return redirect()
                ->route('dashboard.medicine-inventory')
                ->with('error', 'No '.$medicine->name.' on the shelf is past its expiry date.');
        }

        return redirect()
            ->route('dashboard.medicine-inventory')
            ->with('success', 'Removed '.$removed.' expired '.$medicine->unit.' of '.$medicine->name.' from stock.');
    }

    /**
     * Who may READ the inventory.
     *
     * The whole school clinic: the nurse, clinic staff, and the Clinic Teacher
     * covering the clinic — "are we running out of paracetamol" is a question
     * each of them has to be able to answer. Writing it is a narrower right;
     * see requireStockWriter().
     */
    private const VIEW_ROLES = ['school_nurse', 'clinic_staff', 'clinic_teacher', 'system_admin'];

    /**
     * Who may CHANGE what the school owns — Add Medicine and Receive Stock.
     *
     * Deliberately not the Clinic Teacher. Creating a stock item and booking
     * in a delivery decide what the school holds and what every other screen
     * counts; a teacher covering the clinic reads the shelf and draws on it
     * through a consultation, and the one draw they may make is governed by
     * App\Support\DispensingRights. Clinic staff keep both rights they already
     * had.
     *
     * The rail simply not offering the buttons is not enforcement — a stale
     * tab, a replayed form or a hand-made request reaches these endpoints all
     * the same — so the boundary is drawn here.
     */
    private const STOCK_WRITE_ROLES = ['school_nurse', 'clinic_staff', 'system_admin'];

    /** May this session change the school's stock records? */
    public static function mayWriteStock(?string $role): bool
    {
        return in_array((string) $role, self::STOCK_WRITE_ROLES, true);
    }

    /**
     * Redirects a session that may not read the inventory to its own
     * dashboard instead of serving it medicine data.
     */
    private function requireClinicRole(Request $request): ?RedirectResponse
    {
        return $this->requireRole($request, self::VIEW_ROLES);
    }

    /**
     * Redirects a session that may read the inventory but not change it back
     * to the list, saying why, rather than to another role's dashboard — it
     * is their own page and they are entitled to be on it.
     */
    private function requireStockWriter(Request $request): ?RedirectResponse
    {
        if ($redirect = $this->requireClinicRole($request)) {
            return $redirect;
        }

        if (self::mayWriteStock($request->session()->get('active_role'))) {
            return null;
        }

        return redirect()->route('dashboard.medicine-inventory')->with(
            'error',
            'Adding a medicine and receiving a delivery are the School Nurse\'s. '
            .'You can read the inventory, and stock you dispense on a consultation is deducted automatically.'
        );
    }

    /**
     * @param  list<string>  $roles
     */
    private function requireRole(Request $request, array $roles): ?RedirectResponse
    {
        $role = (string) $request->session()->get('active_role', '');
        if (in_array($role, $roles, true)) {
            return null;
        }

        $redirectByRole = [
            'class_adviser' => 'dashboard.class-adviser',
            'clinic_teacher' => 'dashboard.clinic-teacher',
            'school_head' => 'dashboard.school-head',
            'feeding_coor' => 'dashboard.feedingcor-dashboard',
            'system_admin' => 'dashboard.system-admin',
            'school_admin' => 'dashboard.system-admin',
        ];

        return redirect()->route($redirectByRole[$role] ?? 'login');
    }
}
