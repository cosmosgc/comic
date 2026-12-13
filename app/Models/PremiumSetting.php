<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

class PremiumSetting extends Model
{
    private const CONNECT_KEY = 'stripe_connect_settings';

    private const CONNECT_FIELDS = ['enabled', 'livemode', 'amounts', 'commission_bps', 'estimated_fee_bps', 'estimated_fee_fixed_cents'];

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    /**
     * @return array<string, array{path: string, type: string, label: string, hint: string}>
     */
    public static function definitions(): array
    {
        return [
            'enabled' => [
                'path' => 'enabled',
                'type' => 'bool',
                'label' => 'Oferecer apoio premium',
                'hint' => 'Desligado, novos pagamentos não são oferecidos. Assinantes ainda podem cancelar no portal da Stripe.',
            ],
            'profile_themes' => [
                'path' => 'profile_themes',
                'type' => 'bool',
                'label' => 'Temas de perfil para apoiadores',
                'hint' => 'Avatar, banner e bio permanecem gratuitos para todos.',
            ],
            'forum_banners' => [
                'path' => 'forum_banners',
                'type' => 'bool',
                'label' => 'Exigir premium para novos banners de tópicos',
                'hint' => 'Desligado por padrão. Edição e remoção dos banners existentes continuam livres.',
            ],
            'early_access' => [
                'path' => 'early_access',
                'type' => 'bool',
                'label' => 'Pré-estreia de 1 mês para apoiadores',
                'hint' => 'Usuários logados continuam com 7 dias grátis; apoiadores podem ler até 1 mês antes da publicação.',
            ],
            'currency' => [
                'path' => 'currency',
                'type' => 'currency',
                'label' => 'Moeda da cobrança',
                'hint' => 'Escolha a moeda em que os valores abaixo serão cobrados.',
            ],
            'monthly_amount' => [
                'path' => 'amounts.monthly',
                'type' => 'amount',
                'label' => 'Valor mensal em dinheiro',
                'hint' => 'Na moeda escolhida acima (não em centavos). Ex.: 9,90 = R$ 9,90 se for BRL. Vazio oculta o plano.',
            ],
            'yearly_amount' => [
                'path' => 'amounts.yearly',
                'type' => 'amount',
                'label' => 'Valor anual em dinheiro',
                'hint' => 'Na moeda escolhida acima (não em centavos). Ex.: 99,00 = R$ 99,00 se for BRL. Vazio oculta o plano.',
            ],
            'donations_enabled' => [
                'path' => 'donations_enabled',
                'type' => 'bool',
                'label' => 'Oferecer apoio avulso sem assinatura',
                'hint' => 'Cobrança única pela Stripe; não concede acesso premium nem cria renovação.',
            ],
            'donation_goal_amount' => [
                'path' => 'donation_goal_amount',
                'type' => 'amount',
                'label' => 'Meta mensal de apoio na barra de navegação',
                'hint' => 'Soma apoios avulsos, Premium e gorjetas confirmados em produção no mês atual, na moeda da cobrança. Faturas antigas sem ambiente precisam ser conciliadas. Deixe em branco para ocultar a barra.',
            ],
            'gifts_enabled' => [
                'path' => 'gifts_enabled',
                'type' => 'bool',
                'label' => 'Permitir presentear com premium',
                'hint' => 'Código de uso único para outra conta, válido por um ano. Sem renovação para quem recebe.',
            ],
            'operating_cost_amount' => [
                'path' => 'operating_cost_amount',
                'type' => 'amount',
                'label' => 'Custo mensal de operação (informado manualmente)',
                'hint' => 'Na moeda atual; valor de referência para o painel, não é obtido automaticamente de despesas reais. Vazio oculta a comparação.',
            ],
            'donation_small_amount' => [
                'path' => 'donation_amounts.small',
                'type' => 'amount',
                'label' => 'Primeiro valor de apoio avulso',
                'hint' => 'Na moeda escolhida acima (não em centavos). Vazio oculta esta opção.',
            ],
            'donation_medium_amount' => [
                'path' => 'donation_amounts.medium',
                'type' => 'amount',
                'label' => 'Segundo valor de apoio avulso',
                'hint' => 'Na moeda escolhida acima (não em centavos). Vazio oculta esta opção.',
            ],
            'donation_large_amount' => [
                'path' => 'donation_amounts.large',
                'type' => 'amount',
                'label' => 'Terceiro valor de apoio avulso',
                'hint' => 'Na moeda escolhida acima (não em centavos). Vazio oculta esta opção.',
            ],
        ];
    }

    public static function applyToConfig(): void
    {
        foreach (static::all() as $setting) {
            $definition = static::definitions()[$setting->key] ?? null;
            if ($definition) {
                config([
                    'premium.'.$definition['path'] => $definition['type'] === 'bool'
                        ? filter_var($setting->value, FILTER_VALIDATE_BOOLEAN)
                        : ($setting->value ?: null),
                ]);
            } elseif (in_array($setting->key, ['monthly_price', 'yearly_price'], true)) {
                config(['premium.legacy_prices.'.($setting->key === 'monthly_price' ? 'monthly' : 'yearly') => $setting->value]);
            } elseif ($setting->key === self::CONNECT_KEY) {
                $values = json_decode((string) $setting->value, true);
                if (is_array($values)) {
                    config(['stripe_connect' => array_replace(config('stripe_connect'), Arr::only($values, self::CONNECT_FIELDS))]);
                }
            }
        }
    }

    public static function store(string $key, mixed $value): void
    {
        $definition = static::definitions()[$key];
        static::updateOrCreate(['key' => $key], [
            'value' => $definition['type'] === 'bool' ? ($value ? '1' : '0') : ($value ?: null),
        ]);
    }

    /** @param array{enabled: bool, livemode: bool, amounts: list<int>, commission_bps: int, estimated_fee_bps: int, estimated_fee_fixed_cents: int} $values */
    public static function storeConnectSettings(array $values): void
    {
        static::query()->upsert([
            ['key' => self::CONNECT_KEY, 'value' => json_encode($values, JSON_THROW_ON_ERROR)],
        ], ['key'], ['value']);

        config(['stripe_connect' => array_replace(config('stripe_connect'), $values)]);
    }
}
