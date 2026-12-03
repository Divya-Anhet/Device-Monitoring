<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;

class HomeController extends Controller
{
    /**
     * Redirect the root URL to the Super Admin portal.
     */
    public function index(): RedirectResponse
    {
        return redirect()->route('admin.login');
    }
}
