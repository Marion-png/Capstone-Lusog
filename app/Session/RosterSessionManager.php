<?php

namespace App\Session;

use Illuminate\Session\SessionManager;

/**
 * Laravel's session manager, building the stores that keep the roster out of
 * the stored session (StoresRosterByReference). Drivers, cookie and
 * encryption are configured exactly as before.
 */
class RosterSessionManager extends SessionManager
{
    protected function buildSession($handler)
    {
        return $this->config->get('session.encrypt')
            ? $this->buildEncryptedSession($handler)
            : new RosterStore(
                $this->config->get('session.cookie'),
                $handler,
                $id = null,
                $this->config->get('session.serialization', 'php')
            );
    }

    protected function buildEncryptedSession($handler)
    {
        return new EncryptedRosterStore(
            $this->config->get('session.cookie'),
            $handler,
            $this->container['encrypter'],
            $id = null,
            $this->config->get('session.serialization', 'php'),
        );
    }
}
