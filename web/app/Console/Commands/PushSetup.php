<?php

namespace App\Console\Commands;

use App\Services\BrowserPush;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Crypt,DB};
use Minishlink\WebPush\VAPID;

final class PushSetup extends Command
{
    protected $signature='dmeas:push-setup {--check : Check configuration and database permissions without generating a key}';
    protected $description='Create the local encrypted Web Push key pair once, or check setup';

    public function handle(BrowserPush $push): int
    {
        if (!class_exists(VAPID::class) || !BrowserPush::validContact() || !config('browser_push.enabled')) {
            $this->error('Install minishlink/web-push, enable DMEAS_PUSH_ENABLED and set DMEAS_PUSH_CONTACT=mailto:your-address.');
            return self::FAILURE;
        }
        $file=config('browser_push.file');
        if (!$this->option('check') && !is_file($file)) {
            try {
                $encrypted=Crypt::encryptString(json_encode(VAPID::createVapidKeys(),JSON_THROW_ON_ERROR));
                $folder=dirname($file);
                if (!is_dir($folder) && !mkdir($folder,0700,true)) throw new \RuntimeException();
                if (!file_exists($folder.'/.gitignore')) file_put_contents($folder.'/.gitignore',"*\n!.gitignore\n");
                $fh=fopen($file,'xb');
                if (!$fh) throw new \RuntimeException();
                try {
                    if (fwrite($fh,$encrypted)!==strlen($encrypted)) throw new \RuntimeException();
                } finally { fclose($fh); }
                @chmod($file,0600);
                $this->info('Created one encrypted VAPID key pair outside public.');
            } catch (\Throwable) {
                $this->error('Key generation failed. Check PHP OpenSSL, the app key and storage permissions.');
                return self::FAILURE;
            }
        }
        try {
            $push->sender();
        } catch (\Throwable) {
            $this->error('Signing credentials unavailable. Check the original APP_KEY, private file and PHP extensions.');
            return self::FAILURE;
        }
        $this->info('Web Push configuration | OK');
        if (!$this->option('check')) return self::SUCCESS;
        try {
            if (DB::getDriverName()==='mysql') {
                $who=DB::selectOne('SELECT CURRENT_USER() AS account, DATABASE() AS db_name');
                if ($who->account!=='dmeas_app@localhost' || $who->db_name!=='dmeas_db') throw new \RuntimeException();
                $this->line($who->account.' / '.$who->db_name);
            }
            foreach (['push_devices','push_deliveries'] as $table) {
                $cols=array_diff(DB::getSchemaBuilder()->getColumnListing($table),['id']);
                $list=implode(',',array_map(fn($x)=>DB::connection()->getQueryGrammar()->wrap($x),$cols));
                DB::select("SELECT * FROM $table WHERE 1=0");
                DB::statement("INSERT INTO $table ($list) SELECT $list FROM $table WHERE 1=0");
                if ($table==='push_devices') DB::statement("DELETE FROM $table WHERE 1=0");
                else DB::statement("UPDATE $table SET state=state, attempts=attempts, next_at=next_at,
                    http_code=http_code, changed_at=changed_at WHERE 1=0");
                $this->info("$table | OK");
            }
        } catch (\Throwable) {
            $this->error('Check the application account, migrations and table grants.');
            return self::FAILURE;
        }
        $this->line('Required operations checked. No notification was sent.');
        return self::SUCCESS;
    }
}
