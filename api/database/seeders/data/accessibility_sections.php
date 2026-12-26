<?php

/**
 * @file accessibility_sections.php
 * @path api/database/seeders/data/accessibility_sections.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Template of the accessibility statement of the e-shop (Section 14 of the Czech Act No. 424/2023 Coll., Directive (EU) 2019/882): language => list of [heading, content]. A draft like the other templates (document_sections.php).
 * @dependencies BaseDataSeeder, LegalPlaceholders
 * @note What only the operator knows is a placeholder without a source - [Accessibility check] (who checked the e-shop, when, how and with what
 *   result) and [Known accessibility limitations]. It cannot be published until they are written, so nothing invented gets to the customers.
 */

return [
    'cz' => [
        ['Úvod', "Toto prohlášení popisuje, jak e-shop [Website], který provozuje [Company name], se sídlem [Registered office], IČO: [Company ID], splňuje požadavky na přístupnost podle zákona č. 424/2023 Sb., o požadavcích na přístupnost některých výrobků a služeb. Přístupný e-shop mohou používat i lidé se zrakovým, sluchovým, pohybovým nebo kognitivním postižením."],
        ['Jak e-shop funguje', "V e-shopu si vyberete zboží, vložíte ho do košíku a objednáte. Registrace není potřeba.\n- Zboží najdete v katalogu podle kategorie nebo vyhledáváním.\n- Na stránce zboží jsou popis, cena, dostupnost a případné varianty.\n- V pokladně vyplníte kontakt, vyberete dopravu a platbu a před odesláním vidíte celou objednávku s konečnou cenou.\n- Potvrzení přijde e-mailem. Odkaz v něm vede na stránku objednávky, kde sledujete její stav.\n- Od smlouvy můžete odstoupit formulářem přímo v e-shopu."],
        ['Jaké požadavky plníme a jak', "Vycházíme z pravidel WCAG 2.1, úroveň AA, a z normy EN 301 549.\n- Vnímatelnost: informace mají být dostupné více než jedním smyslem. Obrázky zboží mohou mít textový popis, texty jsou skutečný text, který lze zvětšit nebo přečíst odečítačem.\n- Ovladatelnost: e-shop má jít ovládat i bez myši. Odkazy, tlačítka a pole formulářů jsou dostupné z klávesnice a je vidět, kde právě jste. Vyplnění objednávky není časově omezené.\n- Srozumitelnost: pole formulářů mají popisky a chyba říká slovy, co je potřeba opravit.\n- Robustnost: stránky používají standardní prvky HTML a popisy pro asistivní technologie."],
        ['Bezpečnost a platba', "Objednávka nevyžaduje přihlášení ani heslo. Ochrana formulářů proti robotům běží na pozadí. Pokud zvolíte platbu kartou, zaplatíte na stránce platební brány, kterou provozuje její poskytovatel."],
        ['Přístupnost prodávaného zboží', "Informace o přístupnosti zboží uvádíme v jeho popisu, pokud nám je výrobce, dovozce nebo distributor poskytne."],
        ['Ověření a známá omezení', "Ověření přístupnosti: [Accessibility check]\n\nZnámá omezení: [Known accessibility limitations]"],
        ['Napište nám', "Narazili jste na něco, co nejde použít, nebo potřebujete informaci v jiné podobě? Napište na [Contact e-mail]. S objednávkou vám pomůžeme i jinou cestou. Na vyžádání poskytneme obsah tohoto prohlášení také ve zvukové podobě."],
        ['Dozor', "Na dodržování požadavků na přístupnost e-shopů dohlíží Česká obchodní inspekce ([coi.gov.cz](https://coi.gov.cz)), na kterou se můžete obrátit, když s naší odpovědí nebudete spokojeni."],
    ],
    'en' => [
        ['Introduction', "This statement describes how the e-shop [Website], operated by [Company name], registered office [Registered office], Company ID: [Company ID], meets the accessibility requirements of the Czech Act No. 424/2023 Coll., which implements Directive (EU) 2019/882. An accessible e-shop can also be used by people with a visual, hearing, motor or cognitive disability."],
        ['How the e-shop works', "In the e-shop you choose goods, put them into the cart and order them. No registration is needed.\n- You find goods in the catalogue by category or by searching.\n- The page of the goods shows the description, price, availability and variants, if any.\n- In the checkout you enter your contact, choose the delivery and payment and see the whole order with the final price before sending it.\n- The confirmation comes by e-mail. Its link leads to the page of the order, where you follow its state.\n- You can withdraw from the contract with a form in the e-shop."],
        ['Which requirements we meet and how', "We follow the WCAG 2.1 guidelines, level AA, and the standard EN 301 549.\n- Perceivable: information should be available through more than one sense. Pictures of goods can have a text description, and texts are real text that can be enlarged or read by a screen reader.\n- Operable: the e-shop should work without a mouse. Links, buttons and form fields can be reached from the keyboard and it is visible where you are. There is no time limit for filling in the order.\n- Understandable: form fields have labels and an error says in words what to correct.\n- Robust: the pages use standard HTML elements and descriptions for assistive technologies."],
        ['Security and payment', "An order needs no login or password. The protection of the forms against robots runs in the background. If you choose to pay by card, you pay on the page of the payment gateway, which is operated by its provider."],
        ['Accessibility of the goods', "We state information about the accessibility of goods in their description when the manufacturer, importer or distributor gives it to us."],
        ['Check and known limitations', "Accessibility check: [Accessibility check]\n\nKnown limitations: [Known accessibility limitations]"],
        ['Write to us', "Did you find something you cannot use, or do you need information in another form? Write to [Contact e-mail]. We will help you with the order in another way as well. On request we also provide the content of this statement in audio form."],
        ['Supervision', "The Czech Trade Inspection Authority ([coi.gov.cz](https://coi.gov.cz)) supervises the accessibility of e-shops. You can turn to it if you are not satisfied with our answer."],
    ],
];
