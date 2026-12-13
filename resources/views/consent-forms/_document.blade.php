{{--
    The Sulat-Pahibalo document, shared by every role view.
    $form — HealthConsentForm
    $mode — 'adviser-edit' (service checkboxes live)
          | 'parent'       (consent section inputs live)
          | 'locked'       (fully read-only)
--}}
@php
    use App\Models\HealthConsentForm;
    use App\Support\SchoolLetterhead;
    use App\Support\SchoolSignatories;

    $editServices = ($mode === 'adviser-edit');
    $editConsent  = ($mode === 'parent');

    // The printed form heads DepEd on the left and DOH on the right — the two
    // departments that run these services together. The app's own logo used to
    // sit here, which put a product mark on a government document.
    $docSeals = SchoolLetterhead::seals($form->institution_id ? (int) $form->institution_id : null);

    // The head who signs the letter is this school's, read from `accounts` the
    // same way every other DepEd form in this app reads its signatories. It was
    // a hardcoded name, so every school's letter went out over one school
    // principal's signature. A head the app does not know prints a blank line
    // to sign, never an invented signatory.
    $docPrincipal = SchoolSignatories::notedBy($form->institution_id, (string) $form->school_name);

    // Whether the parent ticked the allergy heading at all. Derived from the
    // three write-ins under it rather than stored, so the box and its children
    // cannot disagree.
    $hasAllergy = filled($form->allergy_food) || filled($form->allergy_medicine) || filled($form->prev_immunization);

    // While the adviser ticks the services, a box the learner is never given
    // — a rule (MR, Td for Grade 7, Iron for female learners) or the school's
    // Health Services Offered — says so beside it, in the words the photo
    // reading uses (ConsentStanding::boxConflict). It is a warning: the
    // letter still sends, and the service reads Not offered.
    $docConflicts = [];
    if ($editServices) {
        $docInstitution = $form->institution_id ? (int) $form->institution_id : null;
        $docRecord = \App\Models\StudentHealthRecord::currentForStudent((string) $form->student_lrn, $docInstitution, (string) $form->school_year);
        $docGrade = \App\Support\LearnerPlacement::gradeNumber((string) $form->grade_level);
        $docSex = $docRecord !== null ? \App\Support\FeedingBeneficiarySummary::sexOf($docRecord) : '';
        $docOffered = \App\Support\HealthServicesOffered::for($docInstitution, (string) $form->school_year);
        foreach (HealthConsentForm::serviceKeys() as $docKey) {
            $docConflicts[$docKey] = \App\Support\ConsentStanding::boxConflict($docKey, $docGrade, $docSex, $docOffered);
        }
    }
@endphp

<div class="doc">
    <div class="doc-header">
        @if (! empty($docSeals['deped']))
            <img src="{{ asset($docSeals['deped']) }}" alt="Department of Education" class="doc-seal doc-seal-left">
        @else
            <span class="doc-seal doc-seal-left doc-seal-placeholder" aria-hidden="true"></span>
        @endif

        <div class="doc-rp">Republic of the Philippines</div>
        <div>{{ HealthConsentForm::DEFAULT_REGION }}</div>
        <div class="doc-form-title">SULAT-PAHIBALO</div>

        @if (! empty($docSeals['doh']))
            <img src="{{ asset($docSeals['doh']) }}" alt="Department of Health" class="doc-seal doc-seal-right">
        @else
            <span class="doc-seal doc-seal-right doc-seal-placeholder" aria-hidden="true"></span>
        @endif
    </div>

    <div class="doc-field"><label>DIVISION:</label><span class="doc-line">{{ $form->division }}</span></div>
    <div class="doc-field"><label>PANGALAN SA ISKWELAHAN:</label><span class="doc-line">{{ $form->school_name }}</span></div>
    <div class="doc-field"><label>ADDRESS SA ISKWELAHAN:</label><span class="doc-line">{{ $form->school_address }}</span></div>
    <div class="doc-field"><label>PETSA:</label><span class="doc-line">{{ \App\Support\SchoolClock::local($form->sent_at)?->format('F j, Y') }}</span></div>
    <div class="doc-field"><label>PANGALAN SA ESTUDYANTE:</label><span class="doc-line">{{ $form->student_name }}</span></div>
    <div class="doc-field"><label>PINUY-ANAN SA ESTUDYANTE:</label><span class="doc-line">{{ $form->student_address }}</span></div>
    <div class="doc-field"><label>PANGALAN SA GINIKANAN / GUARDIAN:</label><span class="doc-line">{{ $form->parent_guardian_name }}</span></div>
    <div class="doc-salutation">Tinahud namong Ginikanan / Guardian:</div>

    <p class="doc-body">
        Ang atong pampublikong iskwelahan magpahigayon ug nagkadaiyang kalihukan ug serbisyong panglawas
        (health services) para sa mga kabataan-estudyante. Inubanan kini sa Department of Health (DOH) ug
        sa Lokal nga Panggamhanan / Local Government Unit (LGU).
    </p>
    <p class="doc-body">Ang mga serbisyong panglawas nga ihatag o ipahigayon mao ang mga musunod:</p>

    <div class="doc-services">
        @foreach (HealthConsentForm::SERVICES as $key => $service)
            <div class="doc-service">
                @if ($editServices)
                    <input type="checkbox" id="svc-{{ $key }}" name="services[]" value="{{ $key }}" @checked($form->hasService($key))>
                    <label for="svc-{{ $key }}">{{ $service['label'] }}</label>
                @else
                    <span class="doc-box">{!! $form->hasService($key) ? '&#10003;' : '' !!}</span>
                    <span>{{ $service['label'] }}</span>
                @endif
            </div>
            {{-- A ticked heading on its own (Pag Purga) is its rows the school
                 offers, so it asks for nothing more. A box the learner is never
                 given says so while it is ticked. --}}
            @if (($docConflicts[$key] ?? null) !== null)
                <p class="doc-rows-required no-print" data-service-conflict="{{ $key }}" role="status" @unless ($form->hasService($key)) hidden @endunless>{{ $docConflicts[$key] }}</p>
            @endif
            @foreach ($service['children'] as $childKey => $childLabel)
                <div class="doc-service doc-child">
                    @if ($editServices)
                        <input type="checkbox" id="svc-{{ $childKey }}" name="services[]" value="{{ $childKey }}" data-heading-row="{{ $key }}" @checked($form->hasService($childKey))>
                        <label for="svc-{{ $childKey }}">{{ $childLabel }}</label>
                    @else
                        <span class="doc-box">{!! $form->hasService($childKey) ? '&#10003;' : '' !!}</span>
                        <span>{{ $childLabel }}</span>
                    @endif
                </div>
                @if (($docConflicts[$childKey] ?? null) !== null)
                    <p class="doc-rows-required no-print" data-service-conflict="{{ $childKey }}" role="status" @unless ($form->hasService($childKey)) hidden @endunless>{{ $docConflicts[$childKey] }}</p>
                @endif
            @endforeach
        @endforeach
    </div>

    <p class="doc-body">
        Kining maong sulat-pahibalo gipadangat kaninyo aron sa pagpasayod sa mga aktibidades ug kalihukang
        panglawas nga ipahigayon dinhi sulod sa iskwelahan sa SY {{ $form->school_year }}. Kon aduna kamo
        pangutana o pagpaklaro kabahin niini, palihug ayaw pagduha-duha pag duol ug pakig istorya sa atong
        School Principal / School Head.
    </p>

    <p style="margin-top:14px;">Daghang Salamat.</p>

    <div class="doc-sign-block">
        <div class="doc-sign-inner">
            <div style="margin-bottom:26px;">Matinahuron,</div>
            <div class="doc-sign-name">{{ $docPrincipal !== '' ? $docPrincipal : '' }}</div>
            <div class="doc-sign-caption">(Pangalan ug Pirma Sa Principal / School Head)</div>
        </div>
    </div>

    <hr class="doc-divider">

    <div class="doc-consent-title">TIMAAN SA PAGDAWAT SA SULAT-PAHIBALO UG PAGTUGOT SA GINIKANAN/GUARDIAN</div>

    <p class="doc-body">
        Kini nagpamatuod nga akong nadawat ug nabasa ang mga detalye niining Sulat-Pahibalo mahitungod sa
        serbisyong panglawas nga mahimong madawat sa akong anak.
    </p>
    <p style="text-align:center; font-style:italic; font-weight:700;">(Palihug butang ug tsek (&#10003;) sulod sa kahon)</p>

    <div class="doc-consent-options">
        {{-- Option 1: consent to all --}}
        <div class="doc-consent-option">
            @if ($editConsent)
                <input type="radio" id="consent-all" name="consent_choice" value="all" @checked(old('consent_choice', $form->consent_choice) === 'all')>
                <label for="consent-all">
            @else
                <span class="doc-box">{!! $form->consent_choice === 'all' ? '&#10003;' : '' !!}</span>
                <span>
            @endif
                {{ HealthConsentForm::CONSENT_TEXT[HealthConsentForm::CONSENT_ALL] }}
            @if ($editConsent) </label> @else </span> @endif
        </div>

        {{-- Option 2: consent with exceptions / specific services --}}
        <div class="doc-consent-option">
            @if ($editConsent)
                <input type="radio" id="consent-specific" name="consent_choice" value="specific" @checked(old('consent_choice', $form->consent_choice) === 'specific')>
                <label for="consent-specific" style="flex:1;">
                    {{ HealthConsentForm::CONSENT_TEXT[HealthConsentForm::CONSENT_SPECIFIC] }}
                    <input type="text" name="consent_exceptions" class="doc-writein" value="{{ old('consent_exceptions', $form->consent_exceptions) }}" placeholder="">
                </label>
            @else
                <span class="doc-box">{!! $form->consent_choice === 'specific' ? '&#10003;' : '' !!}</span>
                <span style="flex:1;">
                    {{ HealthConsentForm::CONSENT_TEXT[HealthConsentForm::CONSENT_SPECIFIC] }}
                    <span class="doc-line" style="display:block;">{{ $form->consent_exceptions }}</span>
                </span>
            @endif
        </div>

        {{-- Option 3: refuse, with reason --}}
        <div class="doc-consent-option">
            @if ($editConsent)
                <input type="radio" id="consent-deny" name="consent_choice" value="deny" @checked(old('consent_choice', $form->consent_choice) === 'deny')>
                <label for="consent-deny" style="flex:1;">
                    {{ HealthConsentForm::CONSENT_TEXT[HealthConsentForm::CONSENT_DENY] }}
                    <input type="text" name="refusal_reason" class="doc-writein" value="{{ old('refusal_reason', $form->refusal_reason) }}" placeholder="">
                </label>
            @else
                <span class="doc-box">{!! $form->consent_choice === 'deny' ? '&#10003;' : '' !!}</span>
                <span style="flex:1;">
                    {{ HealthConsentForm::CONSENT_TEXT[HealthConsentForm::CONSENT_DENY] }}
                    <span class="doc-line" style="display:block;">{{ $form->refusal_reason }}</span>
                </span>
            @endif
        </div>
    </div>

    {{--
        The paper form nests this block, and the nesting carries meaning: the
        three write-ins are *kinds of allergy* under one heading, while
        "Kasamtangang Sakit / Other Illnesses" is a sibling of that heading, not
        a fourth allergy. Rendering all four flat, as this did, reads as though
        an illness were something the child is allergic to.
    --}}
    @php
        $allergyKinds = array_intersect_key(HealthConsentForm::ALLERGY_TEXT, array_flip(['allergy_food', 'allergy_medicine', 'prev_immunization']));
    @endphp

    <div class="doc-consent-options doc-allergy-block">
        <div class="doc-consent-option">
            <span class="doc-box">{!! $hasAllergy ? '&#10003;' : '' !!}</span>
            <span style="flex:1;">{{ HealthConsentForm::ALLERGY_TEXT['allergy'] }}</span>
        </div>

        @foreach ($allergyKinds as $field => $label)
            <div class="doc-consent-option doc-allergy-child">
                @if ($editConsent)
                    <span class="doc-box">{!! old($field, $form->$field) ? '&#10003;' : '' !!}</span>
                    <label style="flex:1;">
                        {{ $label }}
                        <input type="text" name="{{ $field }}" class="doc-writein" value="{{ old($field, $form->$field) }}">
                    </label>
                @else
                    <span class="doc-box">{!! $form->$field ? '&#10003;' : '' !!}</span>
                    <span style="flex:1;">
                        {{ $label }}
                        <span class="doc-line" style="display:block;">{{ $form->$field }}</span>
                    </span>
                @endif
            </div>
        @endforeach

        {{-- A sibling of the allergy heading, exactly as on the paper form. --}}
        <div class="doc-consent-option">
            @if ($editConsent)
                <span class="doc-box">{!! old('other_illness', $form->other_illness) ? '&#10003;' : '' !!}</span>
                <label style="flex:1;">
                    {{ HealthConsentForm::ALLERGY_TEXT['other_illness'] }}
                    <input type="text" name="other_illness" class="doc-writein" value="{{ old('other_illness', $form->other_illness) }}">
                </label>
            @else
                <span class="doc-box">{!! $form->other_illness ? '&#10003;' : '' !!}</span>
                <span style="flex:1;">
                    {{ HealthConsentForm::ALLERGY_TEXT['other_illness'] }}
                    <span class="doc-line" style="display:block;">{{ $form->other_illness }}</span>
                </span>
            @endif
        </div>
    </div>

    <p class="doc-attach-note">(Kon adunay Medical Certificate nga nagpamatuod sa kahimtang panglawas, palihug attach)</p>

    {{-- Parent signature area --}}
    <div class="doc-sign-block">
        <div class="doc-sign-inner">
            @if ($editConsent)
                <div class="sig-pad-wrap no-print">
                    <canvas id="sigPad" width="600" height="160"></canvas>
                    <div class="sig-pad-hint" id="sigHint">Draw your signature here (mouse, finger, or stylus)</div>
                </div>
                <div class="sig-pad-tools no-print">
                    <button type="button" class="cf-btn cf-btn-ghost" id="sigClear">Clear Signature</button>
                </div>
                <input type="hidden" name="signature" id="sigData">
            @elseif ($form->signature)
                <img src="{{ $form->signature }}" alt="Parent signature" class="doc-signature-img">
            @else
                <div style="height:60px;"></div>
            @endif
            <div class="doc-sign-name" style="margin-top:6px;">{{ $form->parent_guardian_name }}</div>
            <div class="doc-sign-caption">(Pangalan ug Pirma Sa Ginikanan o Guardian)</div>
            @if ($form->signed_at)
                <div style="font-size:.78rem; margin-top:4px;">Signed: {{ \App\Support\SchoolClock::local($form->signed_at)?->format('F j, Y g:i A') }}</div>
            @endif
        </div>
    </div>
</div>
@if ($editServices)
    <script @nonce>
    (() => {
        // A box the learner is never given warns while it is ticked. It is a
        // warning, not a stop: the letter still sends.
        document.querySelectorAll('[data-service-conflict]').forEach((notice) => {
            const box = document.getElementById('svc-' + notice.dataset.serviceConflict);
            if (!box) return;
            const sync = () => { notice.hidden = !box.checked; };
            box.addEventListener('change', sync);
            sync();
        });
    })();
    </script>
@endif
