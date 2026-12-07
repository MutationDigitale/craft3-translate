@php use function CraftCms\Cms\t; @endphp
<h1>{{ t('Blade named category', category: 'site') }}</h1>
<p>{{ \CraftCms\Cms\t('Blade qualified', [], 'other') }}</p>
<p>{{ t("Blade double \"quoted\"", ['n' => 1], "site") }}</p>
<p>{{ t('Blade it\'s escaped', category: 'site') }}</p>
<p>{{ t('Blade without category') }}</p>
<p>{{ t($variable, category: 'site') }}</p>
<p>{{ t('Blade variable category', category: $category) }}</p>
<p>{{ $object->t('Blade method', category: 'site') }}</p>
<p>{{ Str::t('Blade static method', category: 'site') }}</p>
<p>{!! t('Blade unescaped', category: 'other') !!}</p>
@php echo t(id: 'Blade named id', category: 'site'); @endphp
