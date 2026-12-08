<?php

namespace App\Session;

use Illuminate\Session\Store;

/** The session store, with the roster stored by reference (StoresRosterByReference). */
class RosterStore extends Store
{
    use StoresRosterByReference;
}
