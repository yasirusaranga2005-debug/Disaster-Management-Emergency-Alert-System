<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\{BrowserPush, MonitoringLog, ProfileEmailCode, ProfilePhoto, ProfileSessions};
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, DB, Hash, Notification, Password};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class MyProfileController extends Controller
{
    private const PRIVATE_HEADERS=['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer'];
    private const SECURITY='routing.profile.security';
    private const MAIN='routing.profile';
    private const PENDING='profile.change';
    private const ROLES=['admin','officer','responder','civilian'];

    private function actor(Request $r): User
    {
        $user=$r->user();
        abort_unless($user && $user->active && in_array($user->role?->code,self::ROLES,true),403);
        return $user;
    }

    private function version(User $u): string
    {
        $data=$u->only(['id','name','phone','email','role_id','active']);
        $data[]=$u->getAuthPassword();
        $data[]=$u->getRawOriginal('email_verified_at');
        return hash_hmac('sha256',json_encode($data,JSON_THROW_ON_ERROR),(string)config('app.key'));
    }

    private function invalid(Request $r,ValidationException $e): never
    {
        // Photo downloads and live polls can change Laravel's previous URL.
        // Always return validation messages to the right page, even without Referer.
        $main=$r->routeIs('routing.profile.details','routing.profile.upload','routing.profile.remove');
        if (!$r->expectsJson()) $r->session()->flash('profile_form',$r->route()->getName());
        throw $e->redirectTo(route($main ? self::MAIN : self::SECURITY));
    }

    private function form(Request $r,array $rules): array
    {
        $user=$this->actor($r);
        $rules['version']=['required','string','size:64'];
        if ($r->query() || array_diff(array_keys($r->all()),[...array_keys($rules),'_token'])) abort(422);
        $validator=validator($r->all(),$rules);
        try { $data=$validator->validate(); }
        catch (ValidationException $e) { $this->invalid($r,$e); }
        abort_unless(hash_equals($this->version($user),$data['version']),409,'Your account changed. Reload the profile.');
        return $data;
    }

    private function lock(Request $r): User
    {
        $user=User::whereKey($this->actor($r)->id)->lockForUpdate()->firstOrFail();
        abort_unless($user->active && in_array($user->role?->code,self::ROLES,true),403);
        abort_unless(hash_equals($this->version($user),$r->input('version')),409,'Your account changed. Reload the profile.');
        return $user;
    }

    private function pending(Request $r,User $u): ?array
    {
        $state=$r->session()->get(self::PENDING);
        if (!$state) return null;
        if ($state['expires']<=now()->timestamp || $state['tries']>=5 ||
            !hash_equals($state['version'],$this->version($u))) {
            $r->session()->forget(self::PENDING);
            return null;
        }
        return $state;
    }

    private function roleInfo(User $u,Request $r): array
    {
        if (!$u->hasVerifiedEmail()) return [];
        if ($u->role->code==='officer') {
            return ['offices'=>DB::table('officer_authorities as oa')
                ->join('authorities as a','a.id','=','oa.authority_id')->join('districts as d','d.id','=','a.district_id')
                ->where('oa.user_id',$u->id)->where('oa.active',true)->where('a.active',true)->where('d.active',true)
                ->orderBy('d.name')->orderBy('a.name')->get(['a.name','d.name as district'])];
        }
        if ($u->role->code==='responder') {
            $team=DB::table('team_members as m')->join('response_teams as t','t.id','=','m.team_id')
                ->join('authorities as a','a.id','=','t.authority_id')->join('districts as d','d.id','=','a.district_id')
                ->where('m.user_id',$u->id)->whereNull('m.left_at')->where('t.active',true)
                ->where('a.active',true)->where('d.active',true)
                ->first(['t.id','t.name','a.name as office','d.name as district']);
            if ($team) $team->state=app(\App\Services\TeamDispatch::class)->teams(null,(int)$team->id)->first()?->state;
            return compact('team');
        }
        if ($u->role->code==='civilian') {
            $now=BrowserPush::now();
            $until=DB::table('alert_locations')->where('user_id',$u->id)
                ->where('selected_at','<=',$now)->where('expires_at','>',$now)->value('expires_at');
            $browser=BrowserPush::browser($r);
            $registered=config('browser_push.enabled') && $browser && DB::table('push_devices')
                ->where('user_id',$u->id)->where('browser_hash',$browser)->where('expires_at','>',$now)->exists();
            return compact('until','registered');
        }
        return [];
    }

    public function show(Request $r)
    {
        $user=$this->actor($r);
        $security=$r->routeIs(self::SECURITY);
        $version=$this->version($user);
        $pending=$this->pending($r,$user);
        $hasPhoto=ProfilePhoto::exists($user);
        $sessions=$security ? ProfileSessions::record($r,$user) : [];
        $activity=$security ? DB::table('audit_logs')->where('actor_id',$user->id)
            ->whereIn('action',['login','logout','password','profile_password','profile_email','profile_devices'])
            ->orderByDesc('recorded_at')->orderByDesc('id')->limit(6)->get(['action','recorded_at']) : collect();
        $login=$security ? null : DB::table('audit_logs')->where('actor_id',$user->id)->where('action','login')->max('recorded_at');
        $local=fn($value)=>$value ? CarbonImmutable::parse($value,'UTC')->setTimezone('Asia/Colombo')->format('d M Y, H:i') : 'No record yet';
        return response()->view('my-profile',compact('user','version','security','pending','hasPhoto','sessions','activity','login','local')
            + ($security ? [] : $this->roleInfo($user,$r)),200,self::PRIVATE_HEADERS);
    }

    public function details(Request $r)
    {
        $input=$this->form($r,[
            'name'=>['required','string','max:120','not_regex:/[\x00-\x1f\x7f]/u'],
            'phone'=>['present','nullable','string','max:25','regex:/^\+?(?:[0-9][ -]?){6,14}[0-9]$/D'],
        ]);
        $changed=DB::transaction(function () use($r,$input) {
            $u=$this->lock($r);
            $u->name=trim($input['name']);
            $u->phone=$input['phone'];
            if (!$u->isDirty(['name','phone'])) return false;
            $u->saveOrFail();
            MonitoringLog::account('profile_details',$u->id);
            return true;
        });
        if ($changed && $r->session()->pull(self::PENDING)) {
            return to_route(self::MAIN)->with('profile_notice','Personal details saved. Request new codes to continue changing your email.');
        }
        return to_route(self::MAIN)->with('profile_notice',$changed?'Personal details saved.':'Your details are already up to date.');
    }

    public function photo(Request $r)
    {
        $user=$this->actor($r);
        abort_unless(ProfilePhoto::exists($user),404);
        $image=ProfilePhoto::read($user);
        abort_unless($image,404);
        return response($image,200,self::PRIVATE_HEADERS+['Content-Type'=>'image/jpeg','X-Content-Type-Options'=>'nosniff',
            'Content-Security-Policy'=>"default-src 'none'; sandbox",'Cross-Origin-Resource-Policy'=>'same-origin']);
    }

    public function upload(Request $r)
    {
        $this->form($r,['photo'=>['required','file','max:2048']]);
        try { $image=ProfilePhoto::prepare($r->file('photo')); }
        catch (ValidationException $e) { $this->invalid($r,$e); }
        return $this->writePhoto($r,$image);
    }

    public function remove(Request $r)
    {
        $this->form($r,[]);
        return $this->writePhoto($r,null);
    }

    private function writePhoto(Request $r,?string $bytes)
    {
        $ok=DB::transaction(function() use($r,$bytes) {
            $u=$this->lock($r);
            try { $saved=$bytes===null ? ProfilePhoto::remove($u) : ProfilePhoto::save($u,$bytes); }
            catch (\Throwable) { return false; }
            if ($saved) MonitoringLog::account('profile_photo',$u->id);
            return $saved;
        });
        if (!$ok) return to_route(self::MAIN)->withErrors(['photo'=>'Could not update your photo. Check private storage.']);
        return to_route(self::MAIN)->with('profile_notice',$bytes===null?'Photo removed.':'Photo saved.');
    }

    private function passwordRule(): array
    {
        return ['bail','required','string',static function ($key,$value,$fail) {
            if (!is_string($value) || strlen($value)>72 || str_contains($value,"\0")) $fail('Use up to 72 bytes without null characters.');
        }];
    }

    private function checkPassword(Request $r,User $u): void
    {
        if (!Hash::check($r->input('current_password'),$u->getAuthPassword())) {
            $this->invalid($r,ValidationException::withMessages(['current_password'=>'The current password is incorrect.']));
        }
    }

    private function renewed(Request $r,User $u,string $message)
    {
        $r->session()->forget(self::PENDING);
        Auth::guard('web')->setUser($u);
        $r->session()->regenerate(true);
        if ($u->role->code==='civilian' && config('browser_push.enabled')) {
            $message.=' Enable browser notifications again on the devices you want to use.';
        }
        return to_route(self::SECURITY)->with('profile_notice',$message);
    }

    public function password(Request $r)
    {
        $this->form($r,['current_password'=>$this->passwordRule(),
            'password'=>[...$this->passwordRule(),'min:15','confirmed','different:current_password'],
            'password_confirmation'=>['required','string']]);
        $user=DB::transaction(function () use ($r) {
            $u=$this->lock($r);
            $this->checkPassword($r,$u);
            $u->password=Hash::make($r->input('password'));
            $u->setRememberToken(Str::random(60));
            $u->saveOrFail();
            Password::deleteToken($u);
            MonitoringLog::account('profile_password',$u->id);
            return $u;
        });
        return $this->renewed($r,$user,'Password changed. Other sessions must sign in again.');
    }

    public function devices(Request $r)
    {
        $this->form($r,['current_password'=>$this->passwordRule()]);
        $user=DB::transaction(function () use ($r) {
            $u=$this->lock($r);
            $this->checkPassword($r,$u);
            Auth::guard('web')->setUser($u);
            Auth::guard('web')->logoutOtherDevices($r->input('current_password'));
            MonitoringLog::account('profile_devices',$u->id);
            return $u;
        });
        return $this->renewed($r,$user,'Other sessions must sign in again. This browser remains signed in.');
    }


    public function email(Request $r)
    {
        $user=$this->actor($r);
        abort_unless($user->hasVerifiedEmail(),403);
        if (is_string($r->input('email'))) $r->merge(['email'=>mb_strtolower(trim($r->input('email')))]);
        $input=$this->form($r,['current_password'=>$this->passwordRule(),
            'email'=>['required','string','email','max:254']]);
        $this->checkPassword($r,$user);
        $address=$input['email'];
        if (mb_strtolower($user->email)===$address || User::where('email',$address)->exists()) {
            return to_route(self::SECURITY)->withErrors(['email'=>'Choose a different, available email address.']);
        }
        $r->session()->forget(self::PENDING);
        $oldCode=(string)random_int(10000000,99999999);
        do { $newCode=(string)random_int(10000000,99999999); } while ($oldCode===$newCode);
        try {
            Notification::route('mail',$user->email)->notify(new ProfileEmailCode($oldCode,false));
            Notification::route('mail',$address)->notify(new ProfileEmailCode($newCode,true));
        } catch (\Throwable) {
            return to_route(self::SECURITY)->withErrors(['email'=>'The two codes could not be sent. Your sign-in email is unchanged.']);
        }
        $r->session()->put(self::PENDING,[
            'version'=>$this->version($user),'email'=>$address,'tries'=>0,'expires'=>now()->addMinutes(15)->timestamp,
            'proof'=>hash_hmac('sha256',$oldCode.'|'.$newCode,(string)config('app.key')),
        ]);
        return to_route(self::SECURITY)->with('profile_notice','Check both inboxes. Your sign-in email has not changed yet.');
    }

    public function cancel(Request $r)
    {
        $this->form($r,[]);
        $r->session()->forget(self::PENDING);
        return to_route(self::SECURITY)->with('profile_notice','Email change cancelled.');
    }

    public function confirm(Request $r)
    {
        $user=$this->actor($r);
        abort_unless($user->hasVerifiedEmail(),403);
        $state=$this->pending($r,$user);
        if (!$state) return to_route(self::SECURITY)->withErrors(['email'=>'Request fresh verification codes.']);
        // Do not let either code become flashed form input.
        $old=$r->input('old_code');
        $new=$r->input('new_code');
        foreach (['old_code','new_code'] as $key) {
            $r->request->remove($key);
            if ($r->isJson()) $r->json()->remove($key);
        }
        $this->form($r,['current_password'=>$this->passwordRule()]);
        $this->checkPassword($r,$user);
        if (!is_string($old) || !is_string($new) || !preg_match('/^[0-9]{8}$/D',$old)
            || !preg_match('/^[0-9]{8}$/D',$new)
            || !hash_equals($state['proof'],hash_hmac('sha256',$old.'|'.$new,(string)config('app.key')))) {
            ++$state['tries'];
            if ($state['tries']>=5) $r->session()->forget(self::PENDING);
            else $r->session()->put(self::PENDING,$state);
            return to_route(self::SECURITY)->withErrors(['codes'=>$state['tries']>=5?'Codes expired. Request fresh codes.':'Check both codes and try again.']);
        }
        $r->session()->forget(self::PENDING);
        try {
            $user=DB::transaction(function () use ($r,$state) {
                $u=$this->lock($r);
                abort_unless($u->hasVerifiedEmail() && hash_equals($state['version'],$this->version($u)),409);
                Password::deleteToken($u);
                $u->email=$state['email'];
                $u->email_verified_at=now('UTC');
                $u->password=Hash::make($r->input('current_password'));
                $u->setRememberToken(Str::random(60));
                $u->saveOrFail();
                Password::deleteToken($u);
                MonitoringLog::account('profile_email',$u->id);
                return $u;
            });
        } catch (UniqueConstraintViolationException) {
            return to_route(self::SECURITY)->withErrors(['email'=>'That address is no longer available. Your sign-in email is unchanged.']);
        }
        return $this->renewed($r,$user,'Both addresses verified. Sign in with your new email next time.');
    }
}
