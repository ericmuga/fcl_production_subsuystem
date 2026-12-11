@extends('layouts.headers.template_header')

@section('main-link')
<a href="{{ route('spices_dashboard') }}" class="navbar-brand">
    <img src="{{ asset('assets/img/fcl1.png') }}" alt="FCL Calibra Logo"
        class="brand-image" style="">
    <span class="brand-text font-weight-light"><strong> FCL Weight Management System | <small>Spices
                Section</small></strong></span>
</a>
@endsection

@section('navlist')
<!-- Left navbar links -->
<ul class="navbar-nav">
    <li class="nav-item">
        <a href="{{ route('spices_dashboard') }}" class="nav-link">Dashboard</a>
    </li>
    @if(config('combined.enabled'))
    <li class="nav-item dropdown">
        <a href="#" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" class="nav-link dropdown-toggle">Planned Orders</a>
        <ul class="dropdown-menu border-0 shadow">
            <li><a href="{{ route('combined_stuffing') }}" class="dropdown-item">Stuffing Station</a></li>
            <li><a href="{{ route('combined_packing') }}" class="dropdown-item">Packing Station</a></li>
            <li><a href="{{ route('chopping_orders') }}" class="dropdown-item">Chopping Station</a></li>
            <li class="dropdown-divider"></li>
            <li><a href="{{ route('combined_orders') }}" class="dropdown-item">Orders, Shifts &amp; Batches</a></li>
            <li><a href="{{ route('combined_demand') }}" class="dropdown-item">Demand per Section</a></li>
        </ul>
    </li>
    @endif
    <li class="nav-item dropdown">
        <a id="dropdownSubMenu1" href="#" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false"
            class="nav-link dropdown-toggle">Spices</a>
        <ul aria-labelledby="dropdownSubMenu1" class="dropdown-menu border-0 shadow">
            <li><a href="{{ route('batches_list', 'open') }}"
                    class="dropdown-item"> Open Batches
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <li><a href="{{ route('batches_list', 'closed') }}"
                    class="dropdown-item"> Closed Batches
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <li><a href="{{ route('batches_list', 'posted') }}"
                    class="dropdown-item"> Posted Batches
                </a>
            </li>
        </ul>
    </li>
    <li class="nav-item dropdown">
        <a id="dropdownSubMenu1" href="#" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false"
            class="nav-link dropdown-toggle">Chopping</a>
        <ul aria-labelledby="dropdownSubMenu1" class="dropdown-menu border-0 shadow">
            <li><a href="{{ route('chopping_batches_list', 'open') }}"
                    class="dropdown-item"> Open Batches
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <li><a href="{{ route('chopping_batches_list', 'closed') }}"
                    class="dropdown-item"> Closed Batches
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <li><a href="{{ route('chopping_batches_list', 'posted') }}"
                    class="dropdown-item"> Posted Batches
                </a>
            </li>
        </ul>
    </li>
    <li class="nav-item dropdown">
        <a id="dropdownSubMenu1" href="#" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false"
            class="nav-link dropdown-toggle">Chopping V2</a>
        <ul aria-labelledby="dropdownSubMenu1" class="dropdown-menu border-0 shadow">
            <li><a href="{{ route('chopping_weigh') }}"
                    class="dropdown-item"> Weigh
                </a>
            </li>                       
        </ul>
    </li>
    <li class="nav-item dropdown">
        <a id="dropdownSubMenu1" href="#" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false"
            class="nav-link dropdown-toggle">Data Management</a>
        <ul aria-labelledby="dropdownSubMenu1" class="dropdown-menu border-0 shadow">
            <li><a href="{{ route('template_list') }}" class="dropdown-item"> Template
                    list
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <li><a href="{{ route('spices_items') }}" class="dropdown-item"> Items list
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <li><a href="{{ route('spices_stock') }}" class="dropdown-item"> Stocks list
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <li><a href="{{ route('spices_physical_stock') }}" class="dropdown-item">
                    Physical Stock
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <!-- Level two dropdown-->
            <li class="dropdown-submenu dropdown-hover">
                <a id="dropdownSubMenu2" href="#" role="button" data-toggle="dropdown" aria-haspopup="true"
                    aria-expanded="false" class="dropdown-item dropdown-toggle">Production</a>
                <ul aria-labelledby="dropdownSubMenu2" class="dropdown-menu border-0 shadow">
                    <li>
                        <a tabindex="-1" href="#" class="dropdown-item"> Spices posted Lines</a>
                    </li>
                    <li class="dropdown-divider"></li>
                    <li>
                        <a tabindex="-1" href="{{ route('chopping_posted_report') }}"
                            class="dropdown-item"> Chopping posted Lines</a>
                    </li>
                    <li class="dropdown-divider"></li>
                    <!-- Level 3 dropdown-->
                    <li class="dropdown-submenu dropdown-hover">
                        <a id="dropdownSubMenu2" href="#" role="button" data-toggle="dropdown"
                            aria-haspopup="true" aria-expanded="false"
                            class="dropdown-item dropdown-toggle">Chopping Summary</a>
                        <ul aria-labelledby="dropdownSubMenu2" class="dropdown-menu border-0 shadow">
                            <li>
                                <a tabindex="-1"
                                    href="{{ route('chopping_posted_report_summary', 'today') }}"
                                    class="dropdown-item"> Today Lines Summary</a>
                            </li>
                        </ul>
                    </li>
                    <li class="dropdown-divider"></li>
                    <li>
                        <a tabindex="-1" href="{{ route('chopping_v2_report') }}"
                            class="dropdown-item"> Chopping V2 Lines</a>
                    </li>
                    <li class="dropdown-divider"></li>
                    <li>
                        <a tabindex="-1" href="{{ route('get_recipe_data') }}"
                            class="dropdown-item"> Recipe Data</a>
                    </li>
                    <li>
                        <a tabindex="-1" href="{{ route('bc_recipes') }}"
                            class="dropdown-item"> Recipes in BC (read-only)</a>
                    </li>
                    <li class="dropdown-divider"></li>
                    <li>
                        <a tabindex="-1" href="{{ route('get_production_data') }}"
                            class="dropdown-item"> Production Data</a>
                    </li>
                </ul>
            </li>
            <!-- End Level two -->
        </ul>
    </li>
    <li class="nav-item dropdown">
        <a id="dropdownSubMenu1" href="#" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false"
            class="nav-link dropdown-toggle">Settings</a>
        <ul aria-labelledby="dropdownSubMenu1" class="dropdown-menu border-0 shadow">
            <li><a href="{{ route('butchery_scale_settings', 'chopping') }}"
                    class="dropdown-item">Scale
                    settings </a></li>
            <li class="dropdown-divider"></li>
        </ul>
    </li>
</ul>
@endsection
