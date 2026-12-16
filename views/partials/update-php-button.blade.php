<form method="POST" action="{{ $action ?? url('/servers/'.$server->id.'/features/server-versions/update-php') }}"
      data-busy="Updating…" data-confirm="{{ $confirm ?? 'Update PHP on '.$server->name.'? PHP-FPM reloads and the workers restart.' }}">
    @csrf
    <input type="hidden" name="restart_workers" value="1">
    <button type="submit" class="button {{ $class ?? '' }}">{{ $label ?? 'Update PHP' }}</button>
</form>
