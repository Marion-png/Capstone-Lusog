{{--
    Upcoming events board, shared across dashboards. Only Event::CREATOR_ROLES
    (school_nurse, for now) can create/edit/remove — everyone else sees a
    read-only list. Self-contained styles, same pattern as
    partials/announcements.blade.php.
--}}
@php
    use App\Models\Event;
    $canCreateEvent = Event::canCreate(session('active_role'));
    $upcomingEvents = \App\Support\SchemaCache::hasTable('events')
        ? Event::forActiveInstitution()->upcoming()->limit(6)->get()
        : collect();

    // Old input belongs to whichever dialog was submitted. The Add and Edit
    // forms share field names, so a failed edit must not leave its values
    // sitting in the Add dialog, and the reverse.
    $addFailed = $errors->event->any();
    $editFailed = $errors->eventEdit->any();
    $editEventId = $editFailed ? (int) old('event_id') : 0;
@endphp
<style>
    .evt-board { background: var(--ann-bg, #fff); border: 1px solid var(--ann-border, #DCE8E0); border-radius: var(--ann-radius, 12px); box-shadow: var(--ann-shadow, 0 1px 4px rgba(5,46,22,.06)); margin-bottom: 18px; }
    .evt-board-head { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; padding: 14px 18px; border-bottom: 1px solid var(--ann-border, #DCE8E0); }
    .evt-board-head svg { width: 17px; height: 17px; color: #1F8A4C; flex-shrink: 0; }
    .evt-board-title { font-family: var(--ann-title-font, inherit); font-size: var(--ann-title-size, .82rem); font-weight: var(--ann-title-weight, 700); color: #1F2D25; }
    .evt-board-sub { font-size: .72rem; color: #617168; margin-left: 4px; }
    .evt-add-toggle { margin-left: auto; display: inline-flex; align-items: center; gap: 6px; background: #126B3A; color: #fff; border: none; border-radius: 8px; padding: 7px 13px; font-size: .76rem; font-weight: 600; cursor: pointer; font-family: inherit; }
    .evt-add-toggle:hover { background: #0d3d20; }
    .evt-add-form { display: none; padding: 14px 18px; border-bottom: 1px solid #DCE8E0; background: #f7faf8; }
    .evt-add-form.open { display: block; }
    .evt-add-form input, .evt-add-form select, .evt-add-form textarea { width: 100%; border: 1px solid #d1dbd5; border-radius: 8px; padding: 8px 10px; font-family: inherit; font-size: .82rem; color: #1d3c31; margin-bottom: 8px; box-sizing: border-box; }
    .evt-add-form textarea { min-height: 54px; resize: vertical; }
    .evt-add-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
    .evt-form-actions { display: flex; gap: 8px; }
    .evt-btn-primary { background: #1F8A4C; color: #fff; border: none; border-radius: 8px; padding: 7px 14px; font-size: .78rem; font-weight: 600; cursor: pointer; font-family: inherit; }
    .evt-btn-ghost { background: #eef3f0; color: #3E5348; border: none; border-radius: 8px; padding: 7px 14px; font-size: .78rem; font-weight: 600; cursor: pointer; font-family: inherit; }
    .evt-flash { margin: 10px 18px 0; padding: 8px 12px; border-radius: 8px; font-size: .78rem; background: #E7F5EC; color: #14653C; border: 1px solid #BFE3CC; }
    .evt-list { max-height: 340px; overflow-y: auto; }
    .evt-item { display: flex; gap: 12px; padding: 12px 18px; border-bottom: 1px solid #eef3f0; }
    .evt-item:last-child { border-bottom: none; }
    .evt-date-badge { flex-shrink: 0; width: 52px; text-align: center; background: #F2FAF5; border: 1px solid #d3ecdd; border-radius: 9px; padding: 5px 0; }
    .evt-date-month { font-size: .62rem; font-weight: 700; color: #1F8A4C; text-transform: uppercase; letter-spacing: .04em; }
    .evt-date-day { font-size: 1.05rem; font-weight: 800; color: #1F2D25; line-height: 1.1; }
    .evt-item-body { flex: 1; min-width: 0; }
    .evt-item-top { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .evt-item-title { font-size: .84rem; font-weight: 700; color: #14321f; }
    .evt-cat-badge { font-size: .62rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; text-transform: uppercase; letter-spacing: .03em; }
    .evt-cat-deadline { background: #FCECEC; color: #b91c1c; }
    .evt-cat-program { background: #E7F5EC; color: #14653C; }
    .evt-item-desc { font-size: .78rem; color: #617168; margin-top: 3px; }
    /* Edit sits before Remove and reads quieter than it: correcting an event
       is the routine act, deleting it the exceptional one. */
    .evt-item-actions { margin-left: auto; flex-shrink: 0; align-self: flex-start; display: flex; align-items: center; gap: 2px; }
    /* Flex, not inline: as a flex item the form is a block, and its button
       would sit on the page's own (taller) text line inside it — a few
       pixels below Edit. */
    .evt-item-delete-form { display: flex; }
    .evt-item-delete-btn { background: none; border: none; border-radius: 5px; color: #b91c1c; font-size: .7rem; font-weight: 600; cursor: pointer; font-family: inherit; padding: 2px 6px; white-space: nowrap; }
    /* Tinted, never underlined — nothing in this app rules a line through a word. */
    .evt-item-delete-btn:hover { background: #FCECEC; }
    .evt-item-edit-btn { background: none; border: none; border-radius: 5px; color: #3E5348; font-size: .7rem; font-weight: 600; cursor: pointer; font-family: inherit; padding: 2px 6px; white-space: nowrap; }
    .evt-item-edit-btn:hover { background: #eef3f0; color: #126B3A; }
    .evt-empty { padding: 22px 18px; text-align: center; color: #94a3b8; font-size: .8rem; }
</style>

<div class="evt-board">
    <div class="evt-board-head">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
        <span class="evt-board-title">Upcoming Events</span>
        <span class="evt-board-sub">scheduled by School Nurse</span>
        @if ($canCreateEvent)
            <button type="button" class="evt-add-toggle" data-bmodal-open="evtAddModal">+ Add Event</button>
        @endif
    </div>

    @if (session('event_success'))
        <div class="evt-flash">{{ session('event_success') }}</div>
    @endif

    @if ($upcomingEvents->isEmpty())
        <div class="evt-empty">No upcoming events.</div>
    @else
        <div class="evt-list">
            @foreach ($upcomingEvents as $item)
                <div class="evt-item">
                    <div class="evt-date-badge">
                        <div class="evt-date-month">{{ $item->event_date->format('M') }}</div>
                        <div class="evt-date-day">{{ $item->event_date->format('d') }}</div>
                    </div>
                    <div class="evt-item-body">
                        <div class="evt-item-top">
                            <span class="evt-item-title">{{ $item->title }}</span>
                            <span class="evt-cat-badge evt-cat-{{ $item->category }}">{{ $item->categoryLabel() }}</span>
                        </div>
                        @if ($item->description)
                            <div class="evt-item-desc">{{ $item->description }}</div>
                        @endif
                    </div>
                    @if ($canCreateEvent)
                        <div class="evt-item-actions">
                            {{-- One edit dialog for the whole board; the row
                                 carries what it opens with. --}}
                            <button type="button" class="evt-item-edit-btn" data-bmodal-open="evtEditModal"
                                    data-evt-edit
                                    data-evt-id="{{ $item->id }}"
                                    data-evt-action="{{ route('events.update', $item) }}"
                                    data-evt-title="{{ $item->title }}"
                                    data-evt-date="{{ $item->event_date->format('Y-m-d') }}"
                                    data-evt-category="{{ $item->category }}"
                                    data-evt-description="{{ $item->description }}">Edit</button>
                            <form method="POST" action="{{ route('events.destroy', $item) }}" class="evt-item-delete-form" data-page-confirm="Remove this event?">
                                @csrf
                                <button type="submit" class="evt-item-delete-btn">Remove</button>
                            </form>
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif
</div>

@if ($canCreateEvent)
    @include('partials.board-modal-assets')

    {{-- Outside .evt-board on purpose: the backdrop is position:fixed and
         must blur the whole dashboard, not sit inside one card. --}}
    <div class="bmodal" id="evtAddModal" role="dialog" aria-modal="true" aria-labelledby="evtAddModalTitle"
         @if ($errors->event->any()) data-bmodal-autoopen @endif>
        <div class="bmodal-panel">
            <form method="POST" action="{{ route('events.store') }}">
                @csrf
                <div class="bmodal-head">
                    <div>
                        <div class="bmodal-eyebrow">Upcoming Events</div>
                        <div class="bmodal-title" id="evtAddModalTitle">Schedule an event</div>
                        <div class="bmodal-sub">Shown on every staff dashboard at {{ session('active_school_name', 'this school') }}.</div>
                    </div>
                    <button type="button" class="bmodal-close" data-bmodal-close aria-label="Close">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </button>
                </div>

                <div class="bmodal-body">
                    <div class="bmodal-field">
                        <label for="evtTitle">Event title</label>
                        <input type="text" id="evtTitle" name="title" maxlength="150" required
                               placeholder="e.g. Grade 7 deworming day"
                               value="{{ $addFailed ? old('title') : '' }}">
                        @if ($errors->event->has('title'))
                            <div class="bmodal-error">{{ $errors->event->first('title') }}</div>
                        @endif
                    </div>

                    <div class="bmodal-field bmodal-grid">
                        <div>
                            <label for="evtDate">Date</label>
                            <input type="date" id="evtDate" name="event_date" required value="{{ $addFailed ? old('event_date') : '' }}">
                            @if ($errors->event->has('event_date'))
                                <div class="bmodal-error">{{ $errors->event->first('event_date') }}</div>
                            @endif
                        </div>
                        <div>
                            <label for="evtCategory">Category</label>
                            <select id="evtCategory" name="category" required>
                                @foreach (Event::CATEGORIES as $key => $label)
                                    <option value="{{ $key }}" @selected($addFailed && old('category') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @if ($errors->event->has('category'))
                                <div class="bmodal-error">{{ $errors->event->first('category') }}</div>
                            @endif
                        </div>
                    </div>

                    <div class="bmodal-field">
                        <label for="evtDescription">Description <span style="text-transform:none;letter-spacing:0;font-weight:500">(optional)</span></label>
                        <textarea id="evtDescription" name="description" maxlength="1000"
                                  placeholder="Anything staff should know in advance...">{{ $addFailed ? old('description') : '' }}</textarea>
                        @if ($errors->event->has('description'))
                            <div class="bmodal-error">{{ $errors->event->first('description') }}</div>
                        @endif
                    </div>
                </div>

                <div class="bmodal-foot">
                    <button type="button" class="bmodal-btn bmodal-btn-ghost" data-bmodal-close>Cancel</button>
                    <button type="submit" class="bmodal-btn bmodal-btn-primary">Schedule event</button>
                </div>
            </form>
        </div>
    </div>

    {{-- Edit. One dialog for every event on the board: the Edit button that
         opens it fills the form and points it at that event. A failed save
         comes back with the event's id in the old input, so the dialog
         re-opens on the same event with what was typed. --}}
    <div class="bmodal" id="evtEditModal" role="dialog" aria-modal="true" aria-labelledby="evtEditModalTitle"
         @if ($editEventId > 0) data-bmodal-autoopen @endif>
        <div class="bmodal-panel">
            <form method="POST" id="evtEditForm" action="{{ $editEventId > 0 ? route('events.update', $editEventId) : '#' }}">
                @csrf
                <input type="hidden" name="event_id" id="evtEditId" value="{{ $editEventId > 0 ? $editEventId : '' }}">
                <div class="bmodal-head">
                    <div>
                        <div class="bmodal-eyebrow">Upcoming Events</div>
                        <div class="bmodal-title" id="evtEditModalTitle">Edit event</div>
                        <div class="bmodal-sub">Shown on every staff dashboard at {{ session('active_school_name', 'this school') }}.</div>
                    </div>
                    <button type="button" class="bmodal-close" data-bmodal-close aria-label="Close">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                    </button>
                </div>

                <div class="bmodal-body">
                    <div class="bmodal-field">
                        <label for="evtEditTitle">Event title</label>
                        <input type="text" id="evtEditTitle" name="title" maxlength="150" required
                               value="{{ $editFailed ? old('title') : '' }}">
                        @if ($errors->eventEdit->has('title'))
                            <div class="bmodal-error">{{ $errors->eventEdit->first('title') }}</div>
                        @endif
                    </div>

                    <div class="bmodal-field bmodal-grid">
                        <div>
                            <label for="evtEditDate">Date</label>
                            <input type="date" id="evtEditDate" name="event_date" required value="{{ $editFailed ? old('event_date') : '' }}">
                            @if ($errors->eventEdit->has('event_date'))
                                <div class="bmodal-error">{{ $errors->eventEdit->first('event_date') }}</div>
                            @endif
                        </div>
                        <div>
                            <label for="evtEditCategory">Category</label>
                            <select id="evtEditCategory" name="category" required>
                                @foreach (Event::CATEGORIES as $key => $label)
                                    <option value="{{ $key }}" @selected($editFailed && old('category') === $key)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @if ($errors->eventEdit->has('category'))
                                <div class="bmodal-error">{{ $errors->eventEdit->first('category') }}</div>
                            @endif
                        </div>
                    </div>

                    <div class="bmodal-field">
                        <label for="evtEditDescription">Description <span style="text-transform:none;letter-spacing:0;font-weight:500">(optional)</span></label>
                        <textarea id="evtEditDescription" name="description" maxlength="1000">{{ $editFailed ? old('description') : '' }}</textarea>
                        @if ($errors->eventEdit->has('description'))
                            <div class="bmodal-error">{{ $errors->eventEdit->first('description') }}</div>
                        @endif
                    </div>
                </div>

                <div class="bmodal-foot">
                    <button type="button" class="bmodal-btn bmodal-btn-ghost" data-bmodal-close>Cancel</button>
                    <button type="submit" class="bmodal-btn bmodal-btn-primary">Save changes</button>
                </div>
            </form>
        </div>
    </div>

    <script @nonce>
    // Fill the edit dialog from the row before it opens. Bound on the board
    // rather than the document: the dialog controller opens on a document
    // listener, and the board's listener runs first, so the fields are filled
    // by the time it focuses the first one.
    (() => {
        const board = document.querySelector('.evt-board');
        const form = document.getElementById('evtEditForm');
        if (!board || !form) return;

        board.addEventListener('click', (event) => {
            const trigger = event.target.closest('[data-evt-edit]');
            if (!trigger) return;

            const data = trigger.dataset;
            form.action = data.evtAction || '#';
            form.querySelector('#evtEditId').value = data.evtId || '';
            form.querySelector('#evtEditTitle').value = data.evtTitle || '';
            form.querySelector('#evtEditDate').value = data.evtDate || '';
            form.querySelector('#evtEditCategory').value = data.evtCategory || '';
            form.querySelector('#evtEditDescription').value = data.evtDescription || '';

            // Messages from a failed save of another event are not about this one.
            form.querySelectorAll('.bmodal-error').forEach((node) => node.remove());
        });
    })();
    </script>
@endif

@include('partials.page-actions')
