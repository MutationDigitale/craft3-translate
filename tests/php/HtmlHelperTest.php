<?php

use mutation\translate\helpers\HtmlHelper;

it('detects HTML, also a tag made by the ICU syntax', function (string $text, bool $html) {
    expect(HtmlHelper::containsHtml($text))->toBe($html);
})->with([
    ['Hello', false],
    ['1 < 2', false],
    ['<b>Hello</b>', true],
    ['<!-- comment -->', true],
    ['{count, plural, other{<}}img src=x>', true],
    ['{count,choice,0#a<|9999#b}img src=x>', true],
    ['1 <| 2', false],
    ['<{tag}>', true],
]);

$text = '<a href="/contact" title="Contact us">Contact</a> <img src="/a.png" alt="A cat"> <strong>bold</strong>';

it('accepts the same tags with translated attribute texts', function (string $translation) use ($text) {
    expect(HtmlHelper::hasSameTags($text, $translation, exact: false))->toBeTrue();
})->with([
    'translated alt and title, other order' => '<strong>gras</strong> <a href="/contact" title="Nous joindre">Joindre</a> <img src="/a.png" alt="Un chat">',
    'unquoted texts' => '<a href="/contact" title=Joindre>J</a> <img src="/a.png" alt=chat> <strong>g</strong>',
    'case and spaces' => '<A HREF="/contact"  TITLE="x">J</A> <img  src="/a.png" alt="c"> <strong>g</strong>',
]);

it('refuses changed or added attributes and tags', function (string $translation) use ($text) {
    expect(HtmlHelper::hasSameTags($text, $translation, exact: false))->toBeFalse();
})->with([
    'handler after a slash' => '<a href="/contact"/onmouseover=alert(1) title="x">J</a> <img src="/a.png" alt="c"> <strong>g</strong>',
    'encoded javascript link' => '<a href="jav&#x61;script:alert(1)" title="x">J</a> <img src="/a.png" alt="c"> <strong>g</strong>',
    'changed link' => '<a href="/evil" title="x">J</a> <img src="/a.png" alt="c"> <strong>g</strong>',
    'handler after alt' => '<a href="/contact" title="x">J</a> <img src="/a.png" alt=c onerror=alert(1)> <strong>g</strong>',
    'quote out of alt' => '<a href="/contact" title="x">J</a> <img src="/a.png" alt="c" " onerror=alert(1)> <strong>g</strong>',
    'new attribute' => '<a href="/contact" title="x" style="x">J</a> <img src="/a.png" alt="c"> <strong>g</strong>',
    'new tag' => '<a href="/contact" title="x">J</a> <img src="/a.png" alt="c"> <strong>g</strong><b>x</b>',
]);

it('needs the same tags exactly in exact mode', function () use ($text) {
    expect(HtmlHelper::hasSameTags($text, '<strong>gras</strong> <a href="/contact" title="Contact us">J</a> <img src="/a.png" alt="A cat">'))->toBeTrue()
        ->and(HtmlHelper::hasSameTags($text, '<a href="/contact" title="Nous joindre">J</a> <img src="/a.png" alt="Un chat"> <strong>g</strong>'))->toBeFalse();
});

it('compares comments and ICU tags as written', function () {
    expect(HtmlHelper::hasSameTags('{n,choice,0#a<|9#b}b>', '{n,choice,0#a<|9#b}img src=/x>'))->toBeFalse();
    expect(HtmlHelper::hasSameTags('x <!-- a --> <{tag}>', 'y <!-- a --> <{tag}>', exact: false))->toBeTrue()
        ->and(HtmlHelper::hasSameTags('x <!-- a -->', 'y <!-- b -->', exact: false))->toBeFalse();
});

it('reads a ">" in a quoted attribute as part of the tag', function () {
    $text = 'See <a title="1>2" href="/x">this</a>';

    // Exact mode (without the HTML permission): a handler added after a slash or a quote isn't the same tag
    expect(HtmlHelper::hasSameTags($text, 'Voir <a title="1>2"/onclick=alert(1) href="/x">ceci</a>'))->toBeFalse()
        ->and(HtmlHelper::hasSameTags($text, 'Voir <a title="1>2" href="/x"onclick=alert(1)>ceci</a>'))->toBeFalse()
        ->and(HtmlHelper::hasSameTags($text, 'Voir <a title="1>2" href="/x">ceci</a>'))->toBeTrue()
        // The text of the title can be translated with the HTML permission, not the link
        ->and(HtmlHelper::hasSameTags($text, 'Voir <a title="1 > 2" href="/x">ceci</a>', exact: false))->toBeTrue()
        ->and(HtmlHelper::hasSameTags($text, 'Voir <a title="1>2" href="/y">ceci</a>', exact: false))->toBeFalse();
});
