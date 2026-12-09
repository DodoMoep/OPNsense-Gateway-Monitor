<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\NotificationTemplate;
use App\Services\Notifications\Format;
use App\Services\Notifications\MessageComposer;
use App\Services\Notifications\Templates\HtmlSanitizer;
use App\Services\Notifications\Templates\SampleData;
use App\Services\Notifications\Templates\TemplateEngine;
use App\Services\Notifications\Templates\TemplateException;
use App\Services\Notifications\Templates\TemplateRenderer;
use App\Services\Notifications\Templates\TemplateRepository;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class NotificationTemplateTest extends TestCase
{
    public function test_engine_supports_values_conditions_and_lists(): void
    {
        $engine = new TemplateEngine;
        $data = ['a' => ['b' => 'x<y'], 'yes' => true, 'no' => false, 'items' => [['n' => 1], ['n' => 2]], 'empty' => []];
        $tpl = '{{a.b}}|{{#if yes}}Y{{else}}N{{/if}}|{{#if no}}Y{{else}}N{{/if}}|{{#unless empty}}E{{/unless}}|{{#each items}}{{@index}}:{{n}};{{/each}}|{{missing}}';
        $this->assertSame('x&lt;y|Y|N|E|1:1;2:2;|', $engine->render($tpl, $data, true));
        $this->assertSame('x<y|Y|N|E|1:1;2:2;|', $engine->render($tpl, $data, false));
        $this->assertSame(['missing'], $engine->unknownPlaceholders());
    }

    public function test_engine_rejects_code_and_broken_templates(): void
    {
        $engine = new TemplateEngine;
        foreach (["{{ system('id') }}", '{{#if a}}open', '{{/if}}', '{{#each a}}{{else}}{{/each}}', '{{ a | upper }}', '{{a}}{{#if x}}{{/each}}'] as $bad) {
            try {
                $engine->validate($bad);
                $this->fail('accepted: '.$bad);
            } catch (TemplateException) {
                $this->addToAssertionCount(1);
            }
        }
        // PHP and Blade syntax stay plain text.
        $this->assertSame('<?php echo 1; ?> @php(x) {!! $y !!}', $engine->render('<?php echo 1; ?> @php(x) {!! $y !!}', [], false));
    }

    public function test_engine_limits_loops(): void
    {
        $this->expectException(TemplateException::class);
        (new TemplateEngine)->render('{{#each a}}{{#each a}}x{{/each}}{{/each}}', ['a' => range(1, 100)], false);
    }

    public function test_sanitizer_removes_active_content(): void
    {
        $html = '<p onclick="x()" style="color:red">Hi</p><script>alert(1)</script><a href="javascript:alert(1)">l</a>'
            .'<img src="data:image/png;base64,AAAA"><a href="data:text/html,x">d</a><iframe src="//x"></iframe>'
            .'<table>{{#each events}}<tr><td>{{time}}</td></tr>{{/each}}</table><a href="{{incident.url}}">ok</a>';
        $clean = (new HtmlSanitizer)->clean($html);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('<iframe', $clean);
        $this->assertStringNotContainsString('data:text/html', $clean);
        $this->assertStringContainsString('data:image/png', $clean);
        $this->assertStringContainsString('<table>{{#each events}}<tr><td>{{time}}</td></tr>{{/each}}</table>', $clean, 'blocks between rows stay in place');
        $this->assertStringContainsString('href="{{incident.url}}"', $clean);
    }

    public function test_all_default_templates_render_without_unknown_placeholders(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09T10:00:00Z'));
        $repository = app(TemplateRepository::class);
        $renderer = app(TemplateRenderer::class);
        foreach (NotificationTemplate::LOCALES as $locale) {
            $f = new Format($locale, 'Europe/Berlin');
            foreach (NotificationTemplate::KEYS as $key) {
                $data = array_replace_recursive(app(MessageComposer::class)->common(null, $f), SampleData::build($key, $f), ['is_test' => true, 'test_label' => 'TEST']);
                $rendered = $renderer->render($repository->default($key, $locale), $data);
                $this->assertSame([], $rendered['unknown'], "{$key}/{$locale}: ".implode(', ', $rendered['unknown']));
                $this->assertStringContainsString('<!DOCTYPE html>', $rendered['html']);
                $this->assertStringNotContainsString('{{', $rendered['html'].$rendered['text'].$rendered['subject'], "{$key}/{$locale}");
                $this->assertStringNotContainsString("\n", $rendered['subject']);
            }
        }
        $f = new Format('de', 'Europe/Berlin');
        $opened = $renderer->render($repository->default('incident_opened', 'de'), array_replace_recursive(app(MessageComposer::class)->common(null, $f), SampleData::build('incident_opened', $f)));
        $this->assertSame('[KRITISCH] RGT – Mehrere WAN-Ausfälle, Failover auf WAN2 LTE', $opened['subject']);
        $this->assertStringContainsString('09.12.2026 10:15:32', $opened['text']);
        $this->assertStringContainsString('Die erfolgreiche Übertragung von Internetverkehr ist dadurch nicht nachgewiesen', $opened['html']);
        $resolved = $renderer->render($repository->default('incident_resolved', 'de'), array_replace_recursive(app(MessageComposer::class)->common(null, $f), SampleData::build('incident_resolved', $f)));
        $this->assertSame('[ENTWARNUNG] RGT – Internetanbindungen wieder verfügbar', $resolved['subject']);
        $this->assertStringContainsString('32 Minuten 43 Sekunden', $resolved['text']);
    }

    public function test_values_are_escaped_in_html_but_not_in_text(): void
    {
        $renderer = app(TemplateRenderer::class);
        $rendered = $renderer->render(['subject' => '{{x}}', 'html' => '<b>{{x}}</b>', 'text' => '{{x}}'], ['x' => '<script>alert(1)</script>']);
        $this->assertStringContainsString('<b>&lt;script&gt;alert(1)&lt;/script&gt;</b>', $rendered['html']);
        $this->assertSame("<script>alert(1)</script>\n", $rendered['text']);
    }

    public function test_customer_and_set_specific_templates_override_defaults(): void
    {
        $customer = Customer::factory()->create();
        NotificationTemplate::create(['customer_id' => null, 'set_name' => 'default', 'template_key' => 'notice', 'locale' => 'de', 'subject' => 'G', 'body_html' => 'g', 'body_text' => 'g']);
        NotificationTemplate::create(['customer_id' => $customer->id, 'set_name' => 'vip', 'template_key' => 'notice', 'locale' => 'de', 'subject' => 'C', 'body_html' => 'c', 'body_text' => 'c']);
        $repo = app(TemplateRepository::class);
        $this->assertSame('C', $repo->resolve($customer->id, 'vip', 'notice', 'de')['subject']);
        $this->assertSame('G', $repo->resolve($customer->id, null, 'notice', 'de')['subject']);
        $this->assertSame('default', $repo->resolve($customer->id, null, 'notice', 'en')['source']);
        NotificationTemplate::query()->update(['is_active' => false]);
        $this->assertSame('default', $repo->resolve($customer->id, 'vip', 'notice', 'de')['source'], 'reset = default again');
    }

    public function test_durations_and_dates_are_localized(): void
    {
        $de = new Format('de', 'Europe/Berlin');
        $en = new Format('en', 'Europe/Berlin');
        $this->assertSame('32 Minuten 43 Sekunden', $de->duration(1963));
        $this->assertSame('1 hour 5 minutes', $en->duration(3900));
        $this->assertSame('2 Tage 3 Stunden', $de->duration(2 * 86400 + 3 * 3600 + 59));
        $this->assertSame('unbekannt', $de->duration(null));
        $this->assertSame('09.12.2026 10:15:32', $de->dateTime(CarbonImmutable::parse('2026-12-09T09:15:32Z')));
        $this->assertSame('99,871 %', $de->percent(99.871, 3));
    }
}
