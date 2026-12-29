<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Crypt,DB};
use Minishlink\WebPush\{Subscription,WebPush};
use Psr\Http\Client\ClientInterface;

final class BrowserPush
{
    public const COOKIE = 'dm_push_browser';
    private ?array $pair = null;

    public static function now(): string
    {
        return now('UTC')->format('Y-m-d H:i:s.u');
    }

    public static function eligible(User $user): bool
    {
        return $user->active && $user->hasVerifiedEmail() && $user->role?->code === 'civilian';
    }

    public static function browser(Request $request): ?string
    {
        $raw = $request->cookie(self::COOKIE) ?? $request->session()->get(self::COOKIE);
        return is_string($raw) && preg_match('/^[a-f0-9]{64}$/D',$raw) ? hash('sha256',$raw) : null;
    }

    public static function revoke(Request $request): void
    {
        $hash = self::browser($request);
        if ($hash) DB::table('push_devices')->where('browser_hash',$hash)->delete();
        $request->session()->forget(self::COOKIE);
    }

    public static function validContact(): bool
    {
        $value = config('browser_push.contact');
        return is_string($value) && str_starts_with($value,'mailto:') &&
            filter_var(substr($value,7), FILTER_VALIDATE_EMAIL) !== false;
    }

    private function keys(): array
    {
        if (!$this->pair) {
            $path=config('browser_push.file');
            if (!is_file($path)) throw new \RuntimeException('Push credentials are not configured.');
            $this->pair=json_decode(Crypt::decryptString(file_get_contents($path)),true,8,JSON_THROW_ON_ERROR);
        }
        return $this->pair;
    }

    public function publicKey(): ?string
    {
        if (!config('browser_push.enabled') || !self::validContact() || !class_exists(WebPush::class)) return null;
        try {
            $keys=$this->keys();
            return isset($keys['publicKey'],$keys['privateKey']) ? $keys['publicKey'] : null;
        } catch (\Throwable) {
            return null;
        }
    }

    // Only established push hosts and HTTPS default port. Reject userinfo, fragments,
    // redirects, addresses supplied outside the browser format and non-provider URLs.
    public static function supported(string $endpoint): bool
    {
        return strlen($endpoint)<=2048 && (bool)preg_match(
            '~\Ahttps://(?:fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|web\.push\.apple\.com|[a-z0-9-]+\.notify\.windows\.com)/[A-Za-z0-9_./:%?&=+,-]{8,}\z~D',
            $endpoint
        );
    }

    public static function keyBytes(string $value,int $length): bool
    {
        if (!preg_match('/\A[A-Za-z0-9_-]+\z/',$value)) return false;
        $raw=base64_decode(strtr($value,'-_','+/'),true);
        return $raw!==false && strlen($raw)===$length && ($length!==65 || ord($raw[0])===4)
            && rtrim(strtr(base64_encode($raw),'+/','-_'),'=')===$value;
    }

    public function sender(?ClientInterface $client=null): WebPush
    {
        if (!$this->publicKey()) throw new \RuntimeException('Push disabled.');
        $http=$client ?? new \GuzzleHttp\Client(['allow_redirects'=>false,'http_errors'=>false,
            'timeout'=>7,'connect_timeout'=>3,'verify'=>true]);
        $factory=new \GuzzleHttp\Psr7\HttpFactory();
        return new WebPush(['VAPID'=>['subject'=>config('browser_push.contact')]+$this->keys()],
            ['TTL'=>90,'urgency'=>'normal'],$http,$factory,$factory,null,new \Psr\Log\NullLogger());
    }

    public function transmit(WebPush $sender, string $cipher, bool $test,int $ttl): array
    {
        $data=json_decode(Crypt::decryptString($cipher),true,8,JSON_THROW_ON_ERROR);
        if (!self::supported($data['endpoint'])) return [400,0];
        $report=$sender->sendOneNotification(Subscription::create($data+['contentEncoding'=>'aes128gcm']),
            $test ? '{"v":1,"kind":"test"}' : '{"v":1,"kind":"update"}',
            ['TTL'=>max(1,min(90,$ttl)),'topic'=>$test?'dmeas-test':'dmeas-updates']);
        $response=$report->getResponse();
        $retry=$response?->getHeaderLine('Retry-After') ?? '';
        $wait=ctype_digit($retry) ? (int)$retry : ($retry ? max(0,(int)strtotime($retry)-now('UTC')->timestamp) : 0);
        return [$response?->getStatusCode() ?? 0,$wait];
    }
}
