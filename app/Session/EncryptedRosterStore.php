<?php

namespace App\Session;

use Illuminate\Session\EncryptedStore;

/** The encrypted session store, with the roster stored by reference (StoresRosterByReference). */
class EncryptedRosterStore extends EncryptedStore
{
    use StoresRosterByReference;
}
