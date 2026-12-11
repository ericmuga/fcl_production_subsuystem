@extends('layouts.headers.template_header')

@section('main-link')
<a href="{{ route('sausage_dashboard') }}" class="navbar-brand">
    <img src="{{ asset('assets/img/fcl1.png') }}" alt="FCL Calibra Logo"
        class="brand-image" style="">
    <span class="brand-text font-weight-light"><strong> FCL Weight Management System</strong></span>
</a>
@endsection

@section('navlist')
<!-- Left navbar links -->
<ul class="navbar-nav">
    <li class="nav-item">
        <a href="{{ route('sausage_dashboard') }}" class="nav-link">Dashboard</a>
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
            class="nav-link dropdown-toggle">Issue IDTs</a>
        <ul aria-labelledby="dropdownSubMenu1" class="dropdown-menu border-0 shadow">
            <li><a href="{{ route('sausage_idt') }}" class="dropdown-item">Despatch IDTs</a></li>
            <hr class="dropdown-divider"/>
            <li><a href="{{ route('sausage_idt', 'highcare') }}" class="dropdown-item">Continental IDTs</a>
            </li>            
        </ul>
    </li>
    <li class="nav-item dropdown">
        <a id="dropdownSubMenu1" href="#" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false"
            class="nav-link dropdown-toggle">Receive IDT</a>
        <ul aria-labelledby="dropdownSubMenu1" class="dropdown-menu border-0 shadow">
            <li><a href="{{ route('stuffing_weights') }}" class="dropdown-item">Stuffing IDTs</a></li>
            <hr class="dropdown-divider"/>
            <li><a href="{{ route('sausage_idt_receive') }}" class="dropdown-item">Butchery IDTs</a>
            </li>
            <hr class="dropdown-divider" />
            <li><a href="{{ route('list_receive', ['from_location' => '2595', 'to_location' => '2055']) }}" class="dropdown-item">HighCare -IDTs</a>
            </li>
            <hr class="dropdown-divider" />
            <li><a href="{{ route('list_receive', ['from_location' => '3535', 'to_location' => '2055']) }}" class="dropdown-item">Despatch -IDTs</a>
            </li>
            <hr class="dropdown-divider" />
            <li><a href="{{ route('list_receive', ['from_location' => '4450', 'to_location' => '2055']) }}" class="dropdown-item">QA -IDTs</a>
            </li>
        </ul>
    </li>
    <li class="nav-item dropdown">
        <a id="dropdownSubMenu1" href="#" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false"
            class="nav-link dropdown-toggle">Data Management</a>
        <ul aria-labelledby="dropdownSubMenu1" class="dropdown-menu border-0 shadow">
            <li><a href="{{ route('sausage_entries') }}" class="dropdown-item"> Today's
                    Entries
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <li><a href="{{ route('items_list') }}" class="dropdown-item"> Items List
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <li><a href="{{ route('recipe_draft_index') }}" class="dropdown-item"> Recipe Data (Draft)
                </a>
            </li>
            <li><a href="{{ route('stuffing_send') }}" class="dropdown-item"> Send stuffing to BC (by batch ID)
                </a>
            </li>
            <li><a href="{{ route('bc_recipes') }}" class="dropdown-item"> Recipes in BC (read-only)
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <!-- Level two dropdown-->
            <li class="dropdown-submenu dropdown-hover">
                <a id="dropdownSubMenu2" href="#" role="button" data-toggle="dropdown" aria-haspopup="true"
                    aria-expanded="false" class="dropdown-item dropdown-toggle">Reports</a>
                <ul aria-labelledby="dropdownSubMenu2" class="dropdown-menu border-0 shadow">
                    <li>
                        <a tabindex="-1" href="{{ route('sausage_idt_report', 'history') }}"
                            class="dropdown-item"> IDT History</a>
                    </li>
                    <li class="dropdown-divider"></li>
                    <li>
                        <a tabindex="-1" href="{{ route('per_batch_sausage') }}"
                            class="dropdown-item"> Per Batch Today</a>
                    </li>  
                    <li class="dropdown-divider"></li>    
                    <li>
                        <a tabindex="-1" href="{{ route('export_stuffing_weights_history') }}"
                            class="dropdown-item"> Stuffing History</a>
                    </li>                          
                </ul>
            </li>
            <!-- End Level two -->
        </ul>
    </li>
    <li class="nav-item dropdown">
        <a id="dropdownSubMenu1" href="#" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false"
            class="nav-link dropdown-toggle">Scale Settings</a>
        <ul aria-labelledby="dropdownSubMenu1" class="dropdown-menu border-0 shadow">
            <li>
                <a href="{{ route('butchery_scale_settings', ['stuffing', 'sausage']) }}" class="dropdown-item">
                   Scale Settings - Stuffing Weights
                </a>
            </li>
            <li class="dropdown-divider"></li>
            <li>
                <a href="{{ route('butchery_scale_settings', ['continental_mass', 'sausage']) }}" class="dropdown-item">
                   Scale Settings - Continentals Mixes
                </a>
            </li>
        </ul>
    </li>
</ul>
@endsection
