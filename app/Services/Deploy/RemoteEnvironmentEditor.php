<?php

namespace App\Services\Deploy;

use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Parser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class RemoteEnvironmentEditor
{
    public const FIELDS = [
        'CASH_CURRENCY_NAME' => 'Nome da moeda da carteira',
        'SITE_TITLE' => 'Título do site',
        'APP_NAME' => 'Nome da aplicação',
        'APP_DISPLAY_TIMEZONE' => 'Fuso horário exibido',
        'PREMIUM_ENABLED' => 'Oferecer Premium (configuração padrão)',
        'PREMIUM_DONATIONS_ENABLED' => 'Oferecer apoio avulso (configuração padrão)',
        'PREMIUM_GIFTS_ENABLED' => 'Oferecer presentes (configuração padrão)',
        'PREMIUM_CURRENCY' => 'Moeda das cobranças Premium (configuração padrão)',
    ];

    public function __construct(private FtpDeployer $deployer) {}

    /** @return array{rows: array, revision: string, host: string} */
    public function compare(): array
    {
        $ftp = $this->connect();
        $remoteContents = $ftp->read($this->deployer->root().'/.env');
        $remote = $this->entries($remoteContents);
        $host = $this->destination($remote);
        $local = $this->localEntries();
        $rows = [];
        foreach (self::FIELDS as $key => $label) {
            $rows[$key] = [
                'label' => $label,
                'local' => $this->readValue($local, $key),
                'remote' => $this->readValue($remote, $key),
            ];
        }

        return ['rows' => $rows, 'revision' => $this->revision($remoteContents), 'host' => $host];
    }

    public function update(string $key, string $source, ?string $value, string $revision): bool
    {
        if (! isset(self::FIELDS[$key])) {
            throw new DeployException('Esta variável não pode ser editada.');
        }
        $value = $source === 'local' ? $this->readValue($this->localEntries(), $key) : $value;
        if ($value === null || ! $this->isAllowedValue($key, $value)) {
            throw new DeployException('Informe um valor válido para a variável selecionada.');
        }

        $lock = Cache::lock('remote-environment-editor:'.hash('sha256', config('deploy.host').$this->deployer->root()), 180);
        if (! $lock->get()) {
            throw new DeployException('Já há uma edição em andamento. Aguarde e recarregue a página.');
        }
        try {
            $ftp = $this->connect();
            $root = $this->deployer->root();
            $path = $root.'/.env';
            $before = $ftp->read($path);
            if (! hash_equals($this->revision($before), $revision)) {
                throw new DeployException('O .env remoto mudou. Recarregue a página antes de salvar.');
            }
            $entries = $this->entries($before);
            $this->destination($entries);
            $updated = $this->replaceValue($before, $entries, $key, $value);
            if ($updated === $before) {
                return false;
            }
            $staged = $root.'/storage/app/private/.env-editor-'.Str::uuid();
            $renamed = false;
            try {
                $ftp->writeContents($updated, $staged);
                $ftp->restrictFile($staged);
                if ($ftp->read($staged) !== $updated || $ftp->read($path) !== $before) {
                    throw new DeployException('A conferência do arquivo remoto falhou. Nenhuma substituição foi feita.');
                }
                $ftp->renameFile($staged, $path);
                $renamed = true;
                if ($ftp->read($path) !== $updated) {
                    throw new DeployException('Não foi possível confirmar o conteúdo após a substituição. Confira o remoto.');
                }
            } finally {
                if (! $renamed) {
                    try {
                        $ftp->deleteFile($staged);
                    } catch (DeployException) {
                        // O servidor pode já ter movido o arquivo ou não ter concluído o upload.
                    }
                }
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    private function connect(): CurlFtpTransport
    {
        if ($this->deployer->missingConfig() || ! config('deploy.ssl')) {
            throw new DeployException('Configure uma conexão FTPS no painel Deploy para continuar.');
        }
        if (filter_var(config('deploy.host'), FILTER_VALIDATE_IP) && blank(config('deploy.tls_hostname'))) {
            throw new DeployException('Defina FTP_TLS_HOSTNAME com o nome DNS do certificado do servidor FTPS.');
        }
        if (trim((string) config('deploy.public_dir'), '/') !== 'public') {
            throw new DeployException('O editor requer que o diretório público remoto seja public.');
        }
        $ftp = CurlFtpTransport::fromConfig(array_replace(config('deploy'), ['verify_ssl' => true, 'timeout' => 10]));
        try {
            if (! $this->deployer->verify($ftp)['ok']) {
                throw new DeployException('O destino FTPS não é uma instalação verificada deste projeto.');
            }
        } catch (DeployConnectionException) {
            throw new DeployException('Não foi possível verificar a conexão FTPS e o certificado do destino.');
        }

        return $ftp;
    }

    private function destination(array $entries): string
    {
        $urls = $this->matching($entries, 'APP_URL');
        $url = $urls[0]['value'] ?? null;
        if (count($urls) !== 1 || $urls[0]['variables'] || ! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
            throw new DeployException('Não foi possível identificar o endereço da instalação remota.');
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === parse_url((string) config('app.url'), PHP_URL_HOST)) {
            throw new DeployException('O endereço remoto deve ser diferente do ambiente local.');
        }

        return $host;
    }

    private function localEntries(): array
    {
        $path = app()->environmentFilePath();
        $contents = is_readable($path) ? file_get_contents($path) : false;

        return $contents === false ? [] : $this->entries($contents);
    }

    private function entries(string $contents): array
    {
        if (strlen($contents) > 131072) {
            throw new DeployException('O .env excede o tamanho aceito pelo editor.');
        }
        try {
            return array_map(static fn ($entry) => [
                'key' => $entry->getName(),
                'value' => $entry->getValue()->map(static fn ($value) => $value->getChars())->getOrElse(''),
                'variables' => $entry->getValue()->map(static fn ($value) => $value->getVars())->getOrElse([]),
            ], (new Parser)->parse($contents));
        } catch (InvalidFileException) {
            throw new DeployException('O .env contém uma configuração inválida e não pode ser editado pelo painel.');
        }
    }

    private function matching(array $entries, string $key): array
    {
        return array_values(array_filter($entries, static fn (array $entry) => $entry['key'] === $key));
    }

    private function readValue(array $entries, string $key): ?string
    {
        $matches = $this->matching($entries, $key);
        if (count($matches) !== 1 || $matches[0]['variables'] || ! $this->isAllowedValue($key, $matches[0]['value'])) {
            return null;
        }

        return $matches[0]['value'];
    }

    private function replaceValue(string $before, array $entries, string $key, string $value): string
    {
        $matches = $this->matching($entries, $key);
        if (count($matches) > 1) {
            throw new DeployException('A variável está duplicada no .env remoto.');
        }
        if ($this->readValue($entries, $key) === $value) {
            return $before;
        }
        $line = $key.'="'.addcslashes($value, '\\"$').'"';
        $ending = str_contains($before, "\r\n") ? "\r\n" : "\n";
        $pattern = '/^([ \t]*(?:export[ \t]+)?)'.preg_quote($key, '/').'[ \t]*=[^\r\n]*/m';
        $updated = preg_replace_callback($pattern, static fn ($match) => $match[1].$line, $before, -1, $replacements);
        if ($replacements !== count($matches)) {
            throw new DeployException('Não foi possível isolar a linha da variável.');
        }
        if ($replacements === 0) {
            $updated .= (str_ends_with($before, "\n") ? '' : $ending).$line.$ending;
        }
        $new = $this->entries($updated);
        $otherEntries = static fn (array $list) => array_values(array_filter($list, static fn (array $entry) => $entry['key'] !== $key));
        if ($this->readValue($new, $key) !== $value || $otherEntries($entries) !== $otherEntries($new)) {
            throw new DeployException('A alteração afetaria outras variáveis do arquivo.');
        }

        return $updated;
    }

    private function isAllowedValue(string $key, string $value): bool
    {
        if (! preg_match('/\A[^\p{C}]{1,120}\z/u', $value) || trim($value) === '') {
            return false;
        }

        return match ($key) {
            'APP_DISPLAY_TIMEZONE' => in_array($value, timezone_identifiers_list(), true),
            'PREMIUM_CURRENCY' => in_array($value, ['BRL', 'USD', 'EUR'], true),
            'PREMIUM_ENABLED', 'PREMIUM_DONATIONS_ENABLED', 'PREMIUM_GIFTS_ENABLED' => in_array($value, ['true', 'false'], true),
            default => true,
        };
    }

    private function revision(string $contents): string
    {
        return hash_hmac('sha256', $contents, (string) config('app.key'));
    }
}
