<form class="rf-box rm-tools" method="get" action="{{ $manageUrl }}" role="search" aria-label="Filter resources">
    <label for="rm-q">Search
        <span class="rm-field">
            @include('finder.manager-icon',['icon'=>'search'])
            <input id="rm-q" type="search" name="q" maxlength="120" placeholder="Name, district or type" value="{{ $q }}">
        </span>
    </label>
    <label for="rm-district">District
        <select id="rm-district" name="district">
            <option value="">All districts</option>
            @foreach($districts as $d)
                <option value="{{ $d->id }}" @selected((string)$d->id === $district)>{{ $d->name }}{{ $d->active ? '' : ' (inactive)' }}</option>
            @endforeach
        </select>
    </label>
    <label for="rm-type">Resource type
        <select id="rm-type" name="type">
            <option value="">All types</option>
            @foreach($typeOptions as $option)
                <option value="{{ $option }}" @selected($type === $option)>{{ $option }}</option>
            @endforeach
        </select>
    </label>
    <label for="rm-status">Status
        <select id="rm-status" name="status">
            <option value="">All statuses</option>
            <option value="active" @selected($status === 'active')>Active</option>
            <option value="inactive" @selected($status === 'inactive')>Inactive</option>
        </select>
    </label>
    <div class="rm-actions">
        <button type="submit">Apply</button>
        <a href="{{ $manageUrl }}">Reset</a>
    </div>
</form>
<div class="rf-box rm-directory">
    <div class="rm-caption">
        <h2 id="rm-heading">Directory <span class="rm-count">{{ $total }}</span></h2>
        <a href="{{ route('routing.resources') }}">View resource finder →</a>
    </div>
    @if($total)
        <table aria-labelledby="rm-heading" class="rm-table" role="table">
            <thead role="rowgroup"><tr role="row">
                @foreach(['Resource','District','Type','Status','Route','Actions'] as $col)
                    <th scope="col" role="columnheader">{{ $col }}</th>
                @endforeach
            </tr></thead>
            <tbody role="rowgroup">
                @foreach($rows as $item)
                    @php $editUrl = route('routing.resources.manage',['edit'=>$item->resource_key]); @endphp
                    <tr role="row">
                        <th scope="row" role="rowheader">
                            <div class="rm-identity">
                                <span class="rm-icon" data-kind="{{ $item->service }}">@include('finder.manager-icon',['icon'=>$item->service])</span>
                                <a href="{{ $editUrl }}">{{ $item->name }}</a>
                            </div>
                        </th>
                        <td role="cell" data-label="District">{{ $item->district }}@if(!$item->enabled)<small>District inactive</small>@endif</td>
                        <td role="cell" data-label="Type">{{ $item->service }}</td>
                        <td role="cell" data-label="Status"><span class="rm-state {{ $item->active ? 'is-active' : '' }}">{{ $item->active ? 'Active' : 'Inactive' }}</span></td>
                        <td role="cell" data-label="Route">{{ $item->approved ? 'Approved' : ($item->route_name ? 'Draft' : 'No route') }}</td>
                        <td class="rm-operations" role="cell">
                            <div class="rm-actions">
                                <a href="{{ $editUrl }}" aria-label="Edit {{ $item->name }}">@include('finder.manager-icon',['icon'=>'edit']) Edit</a>
                                @if($item->active)
                                    <a class="rm-retire" href="{{ route('routing.resources.manage',['edit'=>$item->resource_key,'panel'=>'deactivate']) }}" aria-label="Deactivate {{ $item->name }}">Deactivate</a>
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if($pages > 1)
            <div class="rm-caption" role="navigation" aria-label="Directory pages">
                <span>Page {{ $page }} of {{ $pages }}</span>
                <div class="rm-actions">
                    @if($page > 1)<a href="{{ route('routing.resources.manage', $filters + ['page'=>$page-1]) }}">← Previous</a>@endif
                    @if($page < $pages)<a href="{{ route('routing.resources.manage', $filters + ['page'=>$page+1]) }}">Next →</a>@endif
                </div>
            </div>
        @endif
    @else
        <div class="rm-empty">
            @if($filters)
                <h3>No matching resources</h3><p>Try another search or <a href="{{ $manageUrl }}">clear the filters</a>.</p>
            @else
                <h3>No resources yet</h3><p>Import a facility or add a new resource to get started.</p>
            @endif
        </div>
    @endif
</div>
