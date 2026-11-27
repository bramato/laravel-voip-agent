<?php

namespace Bramato\VoiceAgent\Commands;

use Bramato\VoiceAgent\DidwwCdr;
use Illuminate\Console\Command;
use RuntimeException;
use SplFileObject;

final class ImportCdr extends Command
{
    protected $signature = 'voice-agent:import-cdr {file} {account} {direction : inbound or outbound}';

    protected $description = 'Reconcile voice usage from a DIDWW CDR CSV export';

    public function handle(DidwwCdr $cdr): int
    {
        $file = new SplFileObject($this->argument('file'));
        $file->setFlags(SplFileObject::READ_CSV);
        $file->setCsvControl(',', '"', '');
        $headers = $file->fgetcsv();
        if (!is_array($headers) || $headers === [null]) {
            $this->error('Missing CDR CSV header.');

            return self::FAILURE;
        }
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0]);
        if (!in_array('Call ID', $headers, true) || !in_array('Date/Time Start (UTC)', $headers, true)) {
            $this->error('Invalid DIDWW CDR CSV header.');

            return self::FAILURE;
        }

        $counts = $cdr->import($this->rows($file, $headers), $this->argument('account'), $this->argument('direction'));
        foreach ($counts as $result => $count) {
            $this->line("$result: $count");
        }

        return $counts['invalid'] > 0 || $counts['unmatched'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function rows(SplFileObject $file, array $headers): iterable
    {
        while (!$file->eof()) {
            $fields = $file->fgetcsv();
            if ($fields === false || $fields === [null]) {
                continue;
            }
            if (count($fields) !== count($headers)) {
                throw new RuntimeException('Invalid CDR CSV row at line '.$file->key().'.');
            }

            yield array_combine($headers, $fields);
        }
    }
}
