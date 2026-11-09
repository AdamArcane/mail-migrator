@extends('admin-settings')
@section('title', 'Users')
@section('settings-content')
<div class="operator-flow settings-flow">
    <div class="page-heading">
        <div><h2>Users</h2><p>Manage workspace accounts and access.</p></div>
        <a class="button" href="{{ route('admin.users.new', absolute: false) }}">Create account</a>
    </div>
    @if(session('operator_notice'))<p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>@endif
    <div class="operator-card table-wrap">
        <table aria-label="Workspace accounts">
            <thead><tr><th scope="col">Email</th><th scope="col">Role</th><th scope="col">Access</th><th scope="col">Actions</th></tr></thead>
            <tbody>
                @foreach($users as $user)
                    <tr>
                        <th scope="row">{{ $user->email }} @if($user->id === auth()->id())<span>(you)</span>@endif</th>
                        <td>{{ $user->role === 'admin' ? 'Administrator' : 'Operator' }}</td>
                        <td><span class="status-pill status-pill--{{ $user->enabled ? 'ready' : 'neutral' }}">{{ $user->enabled ? 'Enabled' : 'Disabled' }}</span></td>
                        <td><a href="{{ route('admin.users.edit', ['id' => $user->id], false) }}" aria-label="Edit {{ $user->email }}">Edit</a></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @if($users->hasPages())
        <nav class="pagination" aria-label="User pages">
            @if($users->previousPageUrl())<a href="{{ $users->previousPageUrl() }}">Previous</a>@endif
            <span>Page {{ $users->currentPage() }} of {{ $users->lastPage() }}</span>
            @if($users->nextPageUrl())<a href="{{ $users->nextPageUrl() }}">Next</a>@endif
        </nav>
    @endif
</div>
@endsection
