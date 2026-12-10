<?php

namespace ReverseProxy;

use App\Contracts\Plugins\HasPluginSettings;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

class ReverseProxyPlugin implements HasPluginSettings, Plugin
{
    use EnvironmentWriterTrait;

    public function getId(): string
    {
        return 'reverse-proxy';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title();

        $panel->discoverResources(plugin_path($this->getId(), "src/Filament/$id/Resources"), "ReverseProxy\\Filament\\$id\\Resources");
        $panel->discoverPages(plugin_path($this->getId(), "src/Filament/$id/Pages"), "ReverseProxy\\Filament\\$id\\Pages");
    }

    public function boot(Panel $panel): void {}

    public function getSettingsFormData(): array
    {
        return [
            'sites_path' => config('reverse-proxy.nginx.sites_path'),
            'certs_path' => config('reverse-proxy.nginx.certs_path'),
            'test_command' => config('reverse-proxy.nginx.test_command'),
            'reload_command' => config('reverse-proxy.nginx.reload_command'),
            'command_timeout' => (int) config('reverse-proxy.nginx.command_timeout'),
            'http2_directive' => (bool) config('reverse-proxy.nginx.http2_directive'),
            'websockets' => (bool) config('reverse-proxy.proxy.websockets'),
            'hsts' => (bool) config('reverse-proxy.proxy.hsts'),
            'allowed_domains' => (array) config('reverse-proxy.domains.allowed'),
            'blocked_domains' => (array) config('reverse-proxy.domains.blocked'),
            'dns_check' => (bool) config('reverse-proxy.domains.dns_check'),
            'public_ips' => (array) config('reverse-proxy.domains.public_ips'),
            'letsencrypt' => (bool) config('reverse-proxy.letsencrypt.enabled'),
            'letsencrypt_email' => config('reverse-proxy.letsencrypt.email'),
            'letsencrypt_webroot' => config('reverse-proxy.letsencrypt.webroot'),
            'letsencrypt_staging' => (bool) config('reverse-proxy.letsencrypt.staging'),
            'letsencrypt_delete' => (bool) config('reverse-proxy.letsencrypt.delete_on_remove'),
        ];
    }

    public function getSettingsForm(): array
    {
        return [
            Section::make(trans('reverse-proxy::strings.settings.nginx'))
                ->columns(2)
                ->schema([
                    TextInput::make('sites_path')
                        ->label(trans('reverse-proxy::strings.settings.sites_path'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.sites_path_help'))
                        ->required(),
                    TextInput::make('certs_path')
                        ->label(trans('reverse-proxy::strings.settings.certs_path'))
                        ->required(),
                    TextInput::make('test_command')
                        ->label(trans('reverse-proxy::strings.settings.test_command'))
                        ->required(),
                    TextInput::make('reload_command')
                        ->label(trans('reverse-proxy::strings.settings.reload_command'))
                        ->required(),
                    TextInput::make('command_timeout')
                        ->label(trans('reverse-proxy::strings.settings.command_timeout'))
                        ->numeric()
                        ->minValue(5)
                        ->maxValue(3600)
                        ->suffix('s')
                        ->required(),
                    Toggle::make('http2_directive')
                        ->label(trans('reverse-proxy::strings.settings.http2_directive'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.http2_directive_help'))
                        ->inline(false),
                ]),
            Section::make(trans('reverse-proxy::strings.settings.proxy'))
                ->columns(2)
                ->schema([
                    Toggle::make('websockets')
                        ->label(trans('reverse-proxy::strings.settings.websockets'))
                        ->inline(false),
                    Toggle::make('hsts')
                        ->label(trans('reverse-proxy::strings.settings.hsts'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.hsts_help'))
                        ->inline(false),
                ]),
            Section::make(trans('reverse-proxy::strings.settings.domains'))
                ->columns(2)
                ->schema([
                    TagsInput::make('allowed_domains')
                        ->label(trans('reverse-proxy::strings.settings.allowed_domains'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.allowed_domains_help'))
                        ->placeholder('example.com')
                        ->splitKeys([',', ' ']),
                    TagsInput::make('blocked_domains')
                        ->label(trans('reverse-proxy::strings.settings.blocked_domains'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.blocked_domains_help'))
                        ->placeholder('example.com')
                        ->splitKeys([',', ' ']),
                    Toggle::make('dns_check')
                        ->label(trans('reverse-proxy::strings.settings.dns_check'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.dns_check_help'))
                        ->inline(false)
                        ->live(),
                    TagsInput::make('public_ips')
                        ->label(trans('reverse-proxy::strings.settings.public_ips'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.public_ips_help'))
                        ->placeholder('203.0.113.10')
                        ->splitKeys([',', ' '])
                        ->nestedRecursiveRules(['ip'])
                        ->visible(fn (Get $get) => (bool) $get('dns_check')),
                ]),
            Section::make("Let's Encrypt")
                ->columns(2)
                ->schema([
                    Toggle::make('letsencrypt')
                        ->label(trans('reverse-proxy::strings.settings.letsencrypt'))
                        ->inline(false)
                        ->live(),
                    TextInput::make('letsencrypt_email')
                        ->label(trans('reverse-proxy::strings.settings.letsencrypt_email'))
                        ->email()
                        ->required(fn (Get $get) => (bool) $get('letsencrypt')),
                    TextInput::make('letsencrypt_webroot')
                        ->label(trans('reverse-proxy::strings.settings.letsencrypt_webroot'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.letsencrypt_webroot_help'))
                        ->required(fn (Get $get) => (bool) $get('letsencrypt')),
                    Toggle::make('letsencrypt_staging')
                        ->label(trans('reverse-proxy::strings.settings.letsencrypt_staging'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.letsencrypt_staging_help'))
                        ->inline(false),
                    Toggle::make('letsencrypt_delete')
                        ->label(trans('reverse-proxy::strings.settings.letsencrypt_delete'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.letsencrypt_delete_help'))
                        ->inline(false),
                ]),
        ];
    }

    public function saveSettings(array $data): void
    {
        $list = fn (string $key, string $config) => implode(',', array_map('trim', (array) ($data[$key] ?? config($config, []))));
        $bool = fn (string $key) => ! empty($data[$key]) ? 'true' : 'false';

        $this->writeToEnvironment([
            'REVERSE_PROXY_SITES_PATH' => $data['sites_path'],
            'REVERSE_PROXY_CERTS_PATH' => $data['certs_path'],
            'REVERSE_PROXY_TEST_COMMAND' => $data['test_command'],
            'REVERSE_PROXY_RELOAD_COMMAND' => $data['reload_command'],
            'REVERSE_PROXY_COMMAND_TIMEOUT' => (string) (int) $data['command_timeout'],
            'REVERSE_PROXY_HTTP2_DIRECTIVE' => $bool('http2_directive'),
            'REVERSE_PROXY_WEBSOCKETS' => $bool('websockets'),
            'REVERSE_PROXY_HSTS' => $bool('hsts'),
            'REVERSE_PROXY_ALLOWED_DOMAINS' => $list('allowed_domains', 'reverse-proxy.domains.allowed'),
            'REVERSE_PROXY_BLOCKED_DOMAINS' => $list('blocked_domains', 'reverse-proxy.domains.blocked'),
            'REVERSE_PROXY_DNS_CHECK' => $bool('dns_check'),
            'REVERSE_PROXY_PUBLIC_IPS' => $list('public_ips', 'reverse-proxy.domains.public_ips'),
            'REVERSE_PROXY_LETSENCRYPT' => $bool('letsencrypt'),
            'REVERSE_PROXY_LETSENCRYPT_EMAIL' => $data['letsencrypt_email'] ?? '',
            'REVERSE_PROXY_LETSENCRYPT_WEBROOT' => $data['letsencrypt_webroot'] ?? '',
            'REVERSE_PROXY_LETSENCRYPT_STAGING' => $bool('letsencrypt_staging'),
            'REVERSE_PROXY_LETSENCRYPT_DELETE' => $bool('letsencrypt_delete'),
        ]);

        Notification::make()
            ->title(trans('reverse-proxy::strings.settings.saved'))
            ->success()
            ->send();
    }
}
