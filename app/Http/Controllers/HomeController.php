<?php

namespace App\Http\Controllers;

use Illuminate\View\View;

class HomeController extends Controller
{
    /**
     * Display the application home page.
     */
    public function index(): View
    {
        return view('home');
    }
}
