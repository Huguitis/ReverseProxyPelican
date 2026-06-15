<?php

namespace ReverseProxy;

use App\Contracts\Plugins\HasPluginSettings;
use App\Traits\EnvironmentWriterTrait;
use Filament\Contracts\Plugin;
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

    public function getSettingsForm(): array
    {
        return [
            Section::make(trans('reverse-proxy::strings.settings.sites_path'))
                ->columns(2)
                ->schema([
                    TextInput::make('sites_path')
                        ->label(trans('reverse-proxy::strings.settings.sites_path'))
                        ->hintIcon('tabler-question-mark')
                        ->hintIconTooltip(trans('reverse-proxy::strings.settings.sites_path_help'))
                        ->required()
                        ->default(fn () => config('reverse-proxy.nginx.sites_path')),
                    TextInput::make('certs_path')
                        ->label(trans('reverse-proxy::strings.settings.certs_path'))
                        ->required()
                        ->default(fn () => config('reverse-proxy.nginx.certs_path')),
                    TextInput::make('test_command')
                        ->label(trans('reverse-proxy::strings.settings.test_command'))
                        ->required()
                        ->default(fn () => config('reverse-proxy.nginx.test_command')),
                    TextInput::make('reload_command')
                        ->label(trans('reverse-proxy::strings.settings.reload_command'))
                        ->required()
                        ->default(fn () => config('reverse-proxy.nginx.reload_command')),
                    Toggle::make('websockets')
                        ->label('WebSockets')
                        ->inline(false)
                        ->default(fn () => config('reverse-proxy.proxy.websockets')),
                ]),
            Section::make("Let's Encrypt")
                ->columns(2)
                ->schema([
                    Toggle::make('letsencrypt')
                        ->label(trans('reverse-proxy::strings.settings.letsencrypt'))
                        ->inline(false)
                        ->live()
                        ->default(fn () => config('reverse-proxy.letsencrypt.enabled')),
                    TextInput::make('letsencrypt_email')
                        ->label(trans('reverse-proxy::strings.settings.letsencrypt_email'))
                        ->email()
                        ->required(fn (Get $get) => (bool) $get('letsencrypt'))
                        ->default(fn () => config('reverse-proxy.letsencrypt.email')),
                    TextInput::make('letsencrypt_webroot')
                        ->label(trans('reverse-proxy::strings.settings.letsencrypt_webroot'))
                        ->default(fn () => config('reverse-proxy.letsencrypt.webroot')),
                ]),
        ];
    }

    public function saveSettings(array $data): void
    {
        $this->writeToEnvironment([
            'REVERSE_PROXY_SITES_PATH' => $data['sites_path'],
            'REVERSE_PROXY_CERTS_PATH' => $data['certs_path'],
            'REVERSE_PROXY_TEST_COMMAND' => $data['test_command'],
            'REVERSE_PROXY_RELOAD_COMMAND' => $data['reload_command'],
            'REVERSE_PROXY_WEBSOCKETS' => $data['websockets'] ? 'true' : 'false',
            'REVERSE_PROXY_LETSENCRYPT' => $data['letsencrypt'] ? 'true' : 'false',
            'REVERSE_PROXY_LETSENCRYPT_EMAIL' => $data['letsencrypt_email'] ?? '',
            'REVERSE_PROXY_LETSENCRYPT_WEBROOT' => $data['letsencrypt_webroot'] ?? '',
        ]);

        Notification::make()
            ->title('Settings saved')
            ->success()
            ->send();
    }
}
