<?php

namespace App\Session;

use App\Support\SessionRoster;

use function Illuminate\Support\enum_value;

/**
 * Keeps the session roster out of the stored session (App\Support\
 * SessionRoster): saved as references, rebuilt the first time a request reads
 * it. A request that never reads the roster never rebuilds it, and its saved
 * session carries the references forward untouched.
 *
 * Every way the session can read a key goes through get(), all(), only(),
 * except(), pull() or remove(), so each of those rebuilds the roster first
 * when the key asked for is the roster's.
 */
trait StoresRosterByReference
{
    /** The roster is still in its stored form in this request's attributes. */
    private bool $rosterStored = false;

    /** The roster was rebuilt from references in this request. */
    private bool $rosterExpanded = false;

    protected function loadSession()
    {
        parent::loadSession();

        // A store reused for a second request (the test client does this)
        // still holds the roster it built last time; that is the live one.
        if (array_key_exists(SessionRoster::KEY, $this->attributes)) {
            unset($this->attributes[SessionRoster::STORED_KEY]);
        }

        $this->rosterStored = array_key_exists(SessionRoster::STORED_KEY, $this->attributes);
        $this->rosterExpanded = false;
    }

    public function get($key, $default = null)
    {
        $this->expandRosterFor($key);

        return parent::get($key, $default);
    }

    public function pull($key, $default = null)
    {
        $this->expandRosterFor($key);

        return parent::pull($key, $default);
    }

    public function remove($key)
    {
        $this->expandRosterFor($key);

        return parent::remove($key);
    }

    public function all()
    {
        $this->expandRoster();

        return parent::all();
    }

    public function only(array $keys)
    {
        foreach ($keys as $key) {
            $this->expandRosterFor($key);
        }

        return parent::only($keys);
    }

    public function except(array $keys)
    {
        $this->expandRoster();

        return parent::except($keys);
    }

    public function put($key, $value = null)
    {
        foreach (is_array($key) ? array_keys($key) : [$key] as $name) {
            if ($this->isRoster($name, exact: true)) {
                // The whole roster is being replaced: what was stored is gone.
                $this->dropStoredRoster();
            } else {
                $this->expandRosterFor($name);
            }
        }

        parent::put($key, $value);
    }

    public function forget($keys)
    {
        foreach ((array) $keys as $name) {
            if ($this->isRoster($name, exact: true)) {
                $this->dropStoredRoster();
            } else {
                $this->expandRosterFor($name);
            }
        }

        parent::forget($keys);
    }

    public function flush()
    {
        $this->rosterStored = false;
        $this->rosterExpanded = false;

        parent::flush();
    }

    public function save()
    {
        $roster = $this->attributes[SessionRoster::KEY] ?? null;
        $stored = $this->rosterStored || ! is_array($roster)
            ? null
            : SessionRoster::compact($roster, $this->attributes['active_institution_id'] ?? null, $this->rosterExpanded);

        if ($stored === null) {
            parent::save();

            return;
        }

        unset($this->attributes[SessionRoster::KEY]);
        $this->attributes[SessionRoster::STORED_KEY] = $stored;

        try {
            parent::save();
        } finally {
            // The request may still be read after it is saved (a test, a
            // terminating middleware): it keeps seeing the roster it built.
            unset($this->attributes[SessionRoster::STORED_KEY]);
            $this->attributes[SessionRoster::KEY] = $roster;
        }
    }

    private function expandRosterFor(mixed $key): void
    {
        if ($this->rosterStored && $this->isRoster($key, exact: false)) {
            $this->expandRoster();
        }
    }

    private function expandRoster(): void
    {
        if (! $this->rosterStored) {
            return;
        }

        $this->rosterStored = false;
        $this->rosterExpanded = true;
        $stored = $this->attributes[SessionRoster::STORED_KEY] ?? null;
        unset($this->attributes[SessionRoster::STORED_KEY]);

        $this->attributes[SessionRoster::KEY] = SessionRoster::expand($stored, $this->attributes['active_institution_id'] ?? null);
    }

    private function dropStoredRoster(): void
    {
        $this->rosterStored = false;
        unset($this->attributes[SessionRoster::STORED_KEY]);
    }

    private function isRoster(mixed $key, bool $exact): bool
    {
        $key = (string) enum_value($key);

        return $key === SessionRoster::KEY
            || $key === SessionRoster::STORED_KEY
            || (! $exact && str_starts_with($key, SessionRoster::KEY.'.'));
    }
}
