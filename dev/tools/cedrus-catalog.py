#!/usr/bin/env python3
"""Downloads the Cedrus, Weibang and Sunseeker products from cedrus.com.pl.

CEDRUS (Brzeziny) is the Polish importer of Weibang and Sunseeker and sells
them next to its own brand, so one site has all three: name, code, suggested
retail price (gross), photos, description and the technical specification.

The result is written outside the repository (by default to ../cedrus-katalog
next to the theme folder):

    list.json        the product list from the site's REST API
    raw/<id>.json    data read from each product page (cache, re-used on later runs)
    produkty.json    the products of the three brands, in the format wc-import.py reads
    PODSUMOWANIE.txt counts per brand and shop category, products left out and why

    python3 dev/tools/cedrus-catalog.py fetch   download (resumable, 1 request per second)
    python3 dev/tools/cedrus-catalog.py build   build produkty.json from raw/

Prices: the suggested retail price ("Sugerowana cena detaliczna brutto")
only. Products without a price on the site are left out.
"""

import html
import json
import os
import re
import sys
import time
import urllib.error
import urllib.request
from collections import Counter
from html.parser import HTMLParser

HERE = os.path.dirname(os.path.abspath(__file__))
OUT = os.environ.get('CEDRUS_CATALOG_DIR') or os.path.normpath(os.path.join(HERE, '..', '..', '..', 'cedrus-katalog'))
RAW = os.path.join(OUT, 'raw')
SITE = 'https://cedrus.com.pl'
USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) KlinikaTrawnika-katalog/1.0'

# Brand on cedrus.com.pl -> brand in the shop.
BRANDS = {'cedrus': 'Cedrus', 'weibang': 'Weibang', 'sunseeker': 'Sunseeker', 'sunseeker elite': 'Sunseeker'}
# Brand taxonomy terms that are certainly other makers (Cifarelli, Loncin, Rato): not fetched.
OTHER_BRAND_TERMS = {142, 542, 543}


def request(url, attempts=4):
	for attempt in range(attempts):
		try:
			req = urllib.request.Request(url, headers={'User-Agent': USER_AGENT, 'Accept-Language': 'pl-PL,pl;q=0.9'})
			with urllib.request.urlopen(req, timeout=60) as response:
				return response.read().decode('utf-8', 'replace'), dict(response.headers)
		except urllib.error.HTTPError as error:
			if error.code in (404, 410):
				raise
			if attempt == attempts - 1:
				raise
		except (urllib.error.URLError, TimeoutError, OSError):
			if attempt == attempts - 1:
				raise
		time.sleep(10 * (attempt + 1))


# --------------------------------------------------------------------------
# Reading a product page.
# --------------------------------------------------------------------------

class Page(HTMLParser):
	"""Collects the gallery, description, highlights and specification table."""

	KEEP = {'p', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'strong', 'b', 'em', 'i', 'br', 'table', 'thead', 'tbody', 'tr', 'td', 'th', 'sup', 'sub'}

	def __init__(self):
		super().__init__(convert_charrefs=True)
		self.images, self.highlights, self.specs = [], [], []
		self.description = ''
		self.code = ''
		self.depth = 0
		self.mode = None          # 'description', 'highlight', 'spec', 'code'
		self.mode_depth = 0
		self.buffer = []
		self.cell = None
		self.row = []
		self.in_specs = False
		self.strong = None

	def handle_starttag(self, tag, attrs):
		attrs = dict(attrs)
		classes = (attrs.get('class') or '').split()
		if tag not in ('br', 'img', 'source', 'input', 'meta', 'link'):
			self.depth += 1
		if tag == 'img' and 'product-gallery__img' in classes and attrs.get('src'):
			if attrs['src'] not in self.images:
				self.images.append(attrs['src'])
		if self.mode == 'description':
			if tag in self.KEEP:
				self.buffer.append('<br>' if tag == 'br' else '<%s>' % tag)
			return
		if self.mode == 'highlight':
			if tag in ('strong', 'b'):
				self.strong = []
			return
		if tag == 'div' and 'product-description__text' in classes:
			self.mode, self.mode_depth, self.buffer = 'description', self.depth, []
		elif tag == 'li' and 'product-intro__highlight' in classes:
			self.mode, self.mode_depth, self.buffer, self.strong = 'highlight', self.depth, [], None
			self.highlight_title = ''
		elif tag == 'p' and 'product-intro__code' in classes:
			self.mode, self.mode_depth, self.buffer = 'code', self.depth, []
		elif tag == 'table' and 'specs-table__table' in classes:
			self.in_specs = True
		elif self.in_specs and tag == 'tr':
			self.row = []
		elif self.in_specs and tag in ('td', 'th'):
			self.cell = []

	def handle_endtag(self, tag):
		if self.mode == 'description':
			if self.depth == self.mode_depth and tag == 'div':
				self.description = ''.join(self.buffer).strip()
				self.mode = None
			elif tag in self.KEEP and tag != 'br':
				self.buffer.append('</%s>' % tag)
		elif self.mode == 'highlight':
			if tag in ('strong', 'b') and self.strong is not None:
				self.highlight_title = clean(''.join(self.strong))
				self.strong = None
			elif self.depth == self.mode_depth and tag == 'li':
				self.highlights.append((self.highlight_title, clean(''.join(self.buffer))))
				self.mode = None
		elif self.mode == 'code' and self.depth == self.mode_depth and tag == 'p':
			self.code = re.sub(r'^Kod:\s*', '', clean(''.join(self.buffer)))
			self.mode = None
		elif self.in_specs:
			if tag in ('td', 'th') and self.cell is not None:
				self.row.append(clean(''.join(self.cell)))
				self.cell = None
			elif tag == 'tr' and len(self.row) >= 2:
				self.specs.append((self.row[0], self.row[1]))
			elif tag == 'table':
				self.in_specs = False
		if tag not in ('br', 'img', 'source', 'input', 'meta', 'link'):
			self.depth -= 1

	def handle_data(self, data):
		if self.mode == 'description':
			self.buffer.append(html.escape(data, quote=False))
		elif self.mode == 'highlight':
			if self.strong is not None:
				self.strong.append(data)
			else:
				self.buffer.append(data)
		elif self.mode == 'code':
			self.buffer.append(data)
		elif self.cell is not None:
			self.cell.append(data)


def clean(text):
	return re.sub(r'\s+', ' ', html.unescape(text or '')).strip()


def json_ld_product(page):
	for block in re.findall(r'<script type="application/ld\+json"[^>]*>(.*?)</script>', page, re.S):
		try:
			data = json.loads(block)
		except ValueError:
			continue
		if isinstance(data, dict) and data.get('@type') == 'Product':
			return data
	return {}


def read_page(page):
	product = json_ld_product(page)
	parser = Page()
	parser.feed(page)
	offers = product.get('offers') or {}
	if isinstance(offers, list):
		offers = offers[0] if offers else {}
	brand = product.get('brand') or {}
	title = re.search(r'<h1[^>]*class="product-intro__title"[^>]*>(.*?)</h1>', page, re.S)
	breadcrumbs = re.search(r'<nav class="breadcrumbs[^"]*"[^>]*>(.*?)</nav>', page, re.S)
	trail = [clean(re.sub(r'<[^>]+>', '', part)) for part in re.findall(r'<a [^>]*>(.*?)</a>', breadcrumbs.group(1))] if breadcrumbs else []
	return {
		'name': clean(title.group(1)) if title else clean(product.get('name')),
		'sku': clean(product.get('sku')) or parser.code,
		'brand': clean(brand.get('name') if isinstance(brand, dict) else brand),
		'price': offers.get('price') or '',
		'price_type': (offers.get('priceSpecification') or {}).get('priceType', ''),
		'category': clean(product.get('category')) or ' > '.join(trail[1:]),
		'images': parser.images or [i for i in (product.get('image') or []) if isinstance(i, str)],
		'description_html': parser.description,
		'highlights': parser.highlights,
		'specs': parser.specs,
	}


# --------------------------------------------------------------------------
# Downloading.
# --------------------------------------------------------------------------

def product_list():
	items, page = [], 1
	fields = 'id,slug,link,title,marka,kategoria-produktow,etykieta_produktu,date,modified'
	while True:
		body, headers = request('%s/wp-json/wp/v2/produkt?per_page=100&page=%d&_fields=%s' % (SITE, page, fields))
		batch = json.loads(body)
		items += batch
		total_pages = int(headers.get('X-WP-TotalPages') or headers.get('x-wp-totalpages') or 1)
		if page >= total_pages or not batch:
			return items
		page += 1
		time.sleep(1)


def fetch():
	os.makedirs(RAW, exist_ok=True)
	items = product_list()
	with open(os.path.join(OUT, 'list.json'), 'w', encoding='utf-8') as handle:
		json.dump(items, handle, ensure_ascii=False, indent='\t')
	queue = [i for i in items if not (set(i.get('marka') or []) & OTHER_BRAND_TERMS)]
	print('produkty na stronie: %d, do sprawdzenia: %d' % (len(items), len(queue)), file=sys.stderr)
	fetched = skipped = 0
	errors = []
	for number, item in enumerate(queue, 1):
		path = os.path.join(RAW, '%d.json' % item['id'])
		if os.path.exists(path):
			with open(path, encoding='utf-8') as handle:
				cached = json.load(handle)
			if cached.get('modified') == item.get('modified'):
				skipped += 1
				continue
		try:
			page, _ = request(item['link'])
			data = read_page(page)
		except Exception as error:  # noqa: BLE001
			errors.append('%s: %s' % (item['link'], error))
			continue
		data.update(id=item['id'], url=item['link'], modified=item.get('modified'), date=item.get('date'),
			labels=item.get('etykieta_produktu') or [], brand_terms=item.get('marka') or [])
		with open(path + '.tmp', 'w', encoding='utf-8') as handle:
			json.dump(data, handle, ensure_ascii=False)
		os.replace(path + '.tmp', path)
		fetched += 1
		if number % 25 == 0:
			print('%d/%d' % (number, len(queue)), file=sys.stderr, flush=True)
		time.sleep(1)
	print('Pobrane: %d, bez zmian: %d, błędy: %d' % (fetched, skipped, len(errors)))
	for error in errors:
		print('  ' + error)


# --------------------------------------------------------------------------
# Building the catalogue.
# --------------------------------------------------------------------------

# cedrus.com.pl category (the deepest one, as in the breadcrumbs) -> shop
# category. The shop tree is the one of the STIHL import; categories STIHL
# does not have are added next to it.
CATEGORIES = {
	'Koszenie trawnika > Kosiarki > Akcesoria do kosiarek': 'Akcesoria > Akcesoria do kosiarek',
	'Koszenie trawnika > Kosiarki > Kosiarki akumulatorowe': 'Kosiarki > Kosiarki akumulatorowe',
	'Koszenie trawnika > Kosiarki > Kosiarki elektryczne': 'Kosiarki > Kosiarki elektryczne',
	'Koszenie trawnika > Kosiarki > Kosiarki spalinowe': 'Kosiarki > Kosiarki spalinowe',
	'Koszenie trawnika > Kosiarki > Kosiarki wrzecionowe': 'Kosiarki > Kosiarki wrzecionowe',
	'Koszenie trawnika > Kosiarki > Kosiarki do wysokiej trawy': 'Kosiarki > Kosiarki specjalistyczne',
	'Koszenie trawnika > Kosiarki > Kosiarki bijakowe': 'Kosiarki > Kosiarki specjalistyczne',
	'Koszenie trawnika > Kosy > Kosy spalinowe': 'Kosy i podkaszarki > Kosy spalinowe',
	'Koszenie trawnika > Roboty koszące > Akcesoria do robotów': 'Akcesoria > Akcesoria do robotów koszących',
	'Koszenie trawnika > Roboty koszące > Roboty kablowe': 'Roboty koszące > Roboty z przewodem',
	'Koszenie trawnika > Roboty koszące > Roboty bezkablowe': 'Roboty koszące > Roboty bez przewodu',
	'Koszenie trawnika > Traktory ogrodowe': 'Kosiarki > Traktorki ogrodowe',
	'Koszenie trawnika > Traktory ogrodowe > Traktory bez kosza': 'Kosiarki > Traktorki ogrodowe',
	'Koszenie trawnika > Traktory ogrodowe > Traktory z koszem': 'Kosiarki > Traktorki ogrodowe',
	'Koszenie trawnika > Traktory ogrodowe > Traktory zero-skręt': 'Kosiarki > Traktorki ogrodowe',
	'Koszenie trawnika > Traktory ogrodowe > Akcesoria do traktorów': 'Akcesoria > Akcesoria do traktorków',
	'Maszyny budowlane > Betoniarki': 'Maszyny budowlane > Betoniarki',
	'Maszyny budowlane > Kompresory': 'Kompresory i pompy > Kompresory',
	'Maszyny budowlane > Nagrzewnice': 'Maszyny budowlane > Nagrzewnice',
	'Maszyny budowlane > Piły do betonu': 'Przecinarki i pilarki do betonu',
	'Maszyny budowlane > Stopy wibracyjne': 'Maszyny budowlane > Stopy wibracyjne',
	'Maszyny budowlane > Transportery spalinowe': 'Maszyny budowlane > Transportery',
	'Maszyny budowlane > Transportery spalinowe > Akcesoria do transporterów': 'Akcesoria > Akcesoria do transporterów',
	'Maszyny budowlane > Wibratory do betonu': 'Maszyny budowlane > Wibratory do betonu',
	'Maszyny budowlane > Zacieraczki do betonu': 'Maszyny budowlane > Zacieraczki do betonu',
	'Maszyny budowlane > Zagęszczarki spalinowe': 'Maszyny budowlane > Zagęszczarki',
	'Narzędzia akumulatorowe > System 20V > Dmuchawy': 'Dmuchawy i odkurzacze > Dmuchawy',
	'Narzędzia akumulatorowe > System 20V > Kosy': 'Kosy i podkaszarki > Kosy akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Nożyce do żywopłotu': 'Nożyce do żywopłotu > Akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Pilarki': 'Pilarki > Pilarki akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Opryskiwacze': 'Opryskiwacze',
	'Narzędzia akumulatorowe > System 20V > Sekatory': 'Narzędzia ręczne > Narzędzia ogrodowe',
	'Narzędzia akumulatorowe > System 20V > Myjki i czyszczenie kostki': 'Myjki ciśnieniowe',
	'Narzędzia akumulatorowe > System 20V > Gwoździarki': 'Elektronarzędzia akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Klucze i zakrętaki udarowe': 'Elektronarzędzia akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Kompresory i pompki': 'Elektronarzędzia akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Latarki i lampy': 'Elektronarzędzia akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Odkurzacze': 'Elektronarzędzia akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Pistolety': 'Elektronarzędzia akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Piły i wyrzynarki': 'Elektronarzędzia akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Szlifierki': 'Elektronarzędzia akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Wentylatory': 'Elektronarzędzia akumulatorowe',
	'Narzędzia akumulatorowe > System 20V > Wkrętarki i wiertarki': 'Elektronarzędzia akumulatorowe',
	'Narzędzia akumulatorowe > System 60V > Akcesoria': 'Akumulatory i ładowarki > Akcesoria do akumulatorów',
	'Narzędzia akumulatorowe > System 60V > Dmuchawy': 'Dmuchawy i odkurzacze > Dmuchawy',
	'Narzędzia akumulatorowe > System 60V > Kosy': 'Kosy i podkaszarki > Kosy akumulatorowe',
	'Narzędzia akumulatorowe > System 60V > Nożyce do żywopłotu': 'Nożyce do żywopłotu > Akumulatorowe',
	'Narzędzia akumulatorowe > System 60V > Pilarki': 'Pilarki > Pilarki akumulatorowe',
	'Pielęgnacja drzew i krzewów > Frezarki do pni': 'Frezarki do pni',
	'Pielęgnacja drzew i krzewów > Nożyce do żywopłotu > Nożyce spalinowe': 'Nożyce do żywopłotu > Spalinowe',
	'Pielęgnacja drzew i krzewów > Opryskiwacze > Opryskiwacze spalinowe': 'Opryskiwacze',
	'Pielęgnacja drzew i krzewów > Opryskiwacze > Akcesoria do opryskiwaczy': 'Akcesoria > Akcesoria do opryskiwaczy',
	'Pielęgnacja drzew i krzewów > Otrząsarki': 'Otrząsarki',
	'Pielęgnacja drzew i krzewów > Pilarki > Akcesoria do pilarek': 'Akcesoria > Akcesoria do pilarek',
	'Pielęgnacja drzew i krzewów > Pilarki > Pilarki spalinowe': 'Pilarki > Pilarki spalinowe',
	'Pielęgnacja drzew i krzewów > Rozdrabniacze do gałęzi > Rozdrabniacze elektryczne': 'Rozdrabniacze',
	'Pielęgnacja drzew i krzewów > Rozdrabniacze do gałęzi > Rozdrabniacze spalinowe': 'Rozdrabniacze',
	'Pielęgnacja drzew i krzewów > Urządzenia wielofunkcyjne': 'Urządzenia wielofunkcyjne',
	'Pielęgnacja drzew i krzewów > Urządzenia wielofunkcyjne > Akcesoria do urządzeń wielofunkcyjnych': 'Akcesoria > Akcesoria do urządzeń wielofunkcyjnych',
	'Pielęgnacja drzew i krzewów > Łuparki do drewna': 'Łuparki do drewna',
	'Pielęgnacja drzew i krzewów > Łuparki do drewna > Akcesoria do łuparek': 'Akcesoria > Akcesoria do łuparek',
	'Pielęgnacja gleby oraz trawnika > Aeratory': 'Uprawa gleby > Wertykulatory i aeratory',
	'Pielęgnacja gleby oraz trawnika > Glebogryzarki > Akcesoria do glebogryzarek': 'Akcesoria > Akcesoria do glebogryzarek',
	'Pielęgnacja gleby oraz trawnika > Glebogryzarki > Glebogryzarki elektryczne': 'Uprawa gleby > Glebogryzarki',
	'Pielęgnacja gleby oraz trawnika > Glebogryzarki > Glebogryzarki spalinowe': 'Uprawa gleby > Glebogryzarki',
	'Pielęgnacja gleby oraz trawnika > Koparki łańcuchowe': 'Uprawa gleby > Koparki łańcuchowe',
	'Pielęgnacja gleby oraz trawnika > Minitraktory rolnicze': 'Uprawa gleby > Minitraktory rolnicze',
	'Pielęgnacja gleby oraz trawnika > Minitraktory rolnicze > Akcesoria do minitraktorów': 'Akcesoria > Akcesoria do minitraktorów',
	'Pielęgnacja gleby oraz trawnika > Traktorki jednoosiowe': 'Uprawa gleby > Traktorki jednoosiowe',
	'Pielęgnacja gleby oraz trawnika > Traktorki jednoosiowe > Akcesoria do traktorków jednoosiowych': 'Akcesoria > Akcesoria do traktorków jednoosiowych',
	'Pielęgnacja gleby oraz trawnika > Wertykulatory': 'Uprawa gleby > Wertykulatory i aeratory',
	'Pielęgnacja gleby oraz trawnika > Wertykulatory > Akcesoria do wertykulatorów': 'Akcesoria > Akcesoria do wertykulatorów',
	'Pielęgnacja gleby oraz trawnika > Wycinarki do darni': 'Uprawa gleby > Wycinarki do darni',
	'Pielęgnacja gleby oraz trawnika > Świdry glebowe': 'Uprawa gleby > Świdry glebowe',
	'Pielęgnacja gleby oraz trawnika > Świdry glebowe > Akcesoria do świdrów glebowych': 'Akcesoria > Akcesoria do świdrów',
	'Pojazdy > Skutery elektryczne': 'Skutery elektryczne',
	'Silniki i akcesoria > Oleje': 'Części i eksploatacja > Oleje i paliwa',
	'Silniki i akcesoria > Z wałem pionowym': 'Silniki',
	'Silniki i akcesoria > Z wałem poziomym': 'Silniki',
	'Urządzenia zasilające i pompy > Agregaty benzynowe': 'Agregaty prądotwórcze',
	'Urządzenia zasilające i pompy > Agregaty z silnikiem Diesla': 'Agregaty prądotwórcze',
	'Urządzenia zasilające i pompy > Stacje zasilające': 'Agregaty prądotwórcze',
	'Urządzenia zasilające i pompy > Akcesoria do agregatów': 'Akcesoria > Akcesoria do agregatów',
	'Urządzenia zasilające i pompy > Motopompy': 'Kompresory i pompy > Pompy wodne',
	'Urządzenia zasilające i pompy > Pompy zanurzeniowe': 'Kompresory i pompy > Pompy wodne',
	'Utrzymanie porządku > Dmuchawy do liści > Dmuchawy spalinowe': 'Dmuchawy i odkurzacze > Dmuchawy',
	'Utrzymanie porządku > Myjki ciśnieniowe': 'Myjki ciśnieniowe',
	'Utrzymanie porządku > Odchwaszczarki': 'Zamiatarki',
	'Utrzymanie porządku > Odkurzacze': 'Dmuchawy i odkurzacze > Odkurzacze ogrodowe',
	'Utrzymanie porządku > Odkurzacze > Odkurzacze naburtowe': 'Dmuchawy i odkurzacze > Odkurzacze ogrodowe',
	'Utrzymanie porządku > Odkurzacze > Odkurzacze z napędem': 'Dmuchawy i odkurzacze > Odkurzacze ogrodowe',
	'Utrzymanie porządku > Odśnieżarki > Odśnieżarki elektryczne': 'Odśnieżarki',
	'Utrzymanie porządku > Odśnieżarki > Odśnieżarki spalinowe': 'Odśnieżarki',
	'Utrzymanie porządku > Zamiatarki spalinowe': 'Zamiatarki',
	'Utrzymanie porządku > Zamiatarki spalinowe > Akcesoria do zamiatarek': 'Akcesoria > Akcesoria do zamiatarek',
}

# (regex on "cedrus.com.pl category | name", shop category): checked before
# CATEGORIES, the first match wins.
RULES = [
	(r'Baterie i ładowarki \|.*ładowark', 'Akumulatory i ładowarki > Ładowarki'),
	(r'Baterie i ładowarki \|', 'Akumulatory i ładowarki > Akumulatory'),
	(r'\| *(Kosiarka|Kosiarki) bębnow', 'Kosiarki > Kosiarki specjalistyczne'),
	(r'^Pielęgnacja gleby oraz trawnika \| *Glebogryzark', 'Uprawa gleby > Glebogryzarki'),
	(r'^Pielęgnacja gleby oraz trawnika \| *Świdr', 'Uprawa gleby > Świdry glebowe'),
	(r'^Pielęgnacja gleby oraz trawnika \| *Wertykulator', 'Uprawa gleby > Wertykulatory i aeratory'),
	(r'^Pielęgnacja gleby oraz trawnika \|', 'Uprawa gleby > Pielęgnacja trawnika'),
	(r'^Koszenie trawnika > Kosiarki \|', 'Kosiarki > Kosiarki spalinowe'),
	(r'^Narzędzia akumulatorowe > System 20V \|', 'Elektronarzędzia akumulatorowe'),
]
RULES = [(re.compile(pattern, re.I), category) for pattern, category in RULES]

# Specification rows -> the shop's global (filterable) attributes.
SPEC_ATTRIBUTES = {
	'Szerokość koszenia': 'Szerokość koszenia',
	'Waga': 'Waga',
	'Waga netto': 'Waga',
	'Masa': 'Waga',
	'Długość prowadnicy': 'Długość prowadnicy',
	'Długość listwy tnącej': 'Długość listwy tnącej',
	'Długość noża': 'Długość listwy tnącej',
	'Pojemność silnika': 'Pojemność skokowa',
	'Pojemność skokowa': 'Pojemność skokowa',
}
POWER_ROWS = ('Moc silnika', 'Moc', 'Moc znamionowa', 'Rzeczywista moc silnika', 'Moc maksymalna')
SPEC_SKIP = re.compile(r'^(Sugerowana cena|Cena|Producent$)', re.I)


def category_of(raw):
	source = raw.get('category') or ''
	text = '%s | %s' % (source, raw.get('name') or '')
	for pattern, category in RULES:
		if pattern.search(text):
			return category
	if not source:
		return 'Akcesoria > Pozostałe akcesoria'
	return CATEGORIES.get(source)


def brand_of(raw):
	"""The brand in the page's data, else the "Producent" row, else the brand in the name."""
	names = [raw.get('brand') or '', dict(raw.get('specs') or []).get('Producent', '')]
	found = re.search(r'\b(Cedrus|Weibang|Sunseeker Elite|Sunseeker)\b', raw.get('name') or '', re.I)
	names.append(found.group(1) if found else '')
	for name in names:
		if name.strip():
			return BRANDS.get(name.strip().lower()), name.strip()
	return None, ''


def number_text(number):
	text = ('%.2f' % number).rstrip('0').rstrip('.')
	return text.replace('.', ',')


def unit_value(value, unit):
	"""'92 cm' -> '92 cm', '191,5kg' -> '191,5 kg', '586 cm3' -> '586 cm³',
	'510 mm' -> '51 cm', '10"' -> '25 cm'. A range or another unit gives ''."""
	value = value.replace('cm3', 'cm³').replace('ccm', 'cm³')
	match = re.match(r'^\s*(\d+(?:[.,]\d+)?)\s*(cm³|cm|mm|kg|"|″)?(?=\s|$|[^\w-])', value)
	if not match:
		return ''
	number = float(match.group(1).replace(',', '.'))
	found = match.group(2) or unit
	if unit == 'cm' and found == 'mm':
		return '%s cm' % number_text(number / 10)
	if unit == 'cm' and found in ('"', '″'):
		return '%d cm' % round(number * 2.54)
	if found != unit:
		return ''
	return '%s %s' % (number_text(number), unit)


def power_value(value):
	"""'4,3 kW / 3600 obr./min' -> '4,3 kW', '2200 W' -> '2,2 kW', '1,97 KM' -> '1,97 KM'."""
	match = re.match(r'^\s*(?:maks\.?\s*)?(\d+(?:[.,]\d+)?)\s*(kW|KM|W)\b', value, re.I)
	if not match:
		return ''
	number = float(match.group(1).replace(',', '.'))
	unit = match.group(2)
	if unit.upper() == 'W':
		return '%s kW' % number_text(number / 1000)
	return '%s %s' % (number_text(number), 'KM' if unit.upper() == 'KM' else 'kW')


def attributes_of(raw, category):
	specs = dict(raw['specs'])
	attributes = {}
	low = (category + ' ' + raw['name']).lower()
	if 'akumulator' in low or 'roboty koszące' in low or re.search(r'\b(20|40|60)v\b', low):
		attributes['Zasilanie'] = 'Akumulatorowe'
	elif 'elektryczn' in low:
		attributes['Zasilanie'] = 'Elektryczne'
	elif 'spalinow' in low or any(k in specs for k in ('Pojemność silnika', 'Model silnika', 'Silnik')):
		attributes['Zasilanie'] = 'Spalinowe'
	voltage = re.search(r'\b(20|40|60)\s?V\b', raw['name']) or re.search(r'System (20|40|60)V', raw.get('category') or '')
	if attributes.get('Zasilanie') == 'Akumulatorowe' and voltage:
		attributes['System akumulatorowy'] = '%s %sV' % (raw['brand_shop'], voltage.group(1))
	for row, name in SPEC_ATTRIBUTES.items():
		if row in specs and name not in attributes:
			unit = {'Waga': 'kg', 'Pojemność skokowa': 'cm³'}.get(name, 'cm')
			value = unit_value(specs[row], unit)
			if value:
				attributes[name] = value
	for row in POWER_ROWS:
		if row in specs and power_value(specs[row]):
			attributes['Moc'] = power_value(specs[row])
			break
	return attributes


def short_description(raw):
	text = clean(re.sub(r'<h\d>.*?</h\d>', ' ', raw['description_html'], flags=re.S))
	text = clean(re.sub(r'<[^>]+>', ' ', text))
	if not text and raw['highlights']:
		return '. '.join(h[0] for h in raw['highlights'][:3] if h[0]) + '.'
	sentences = re.split(r'(?<=[.!?])\s+(?=[A-ZĄĆĘŁŃÓŚŹŻ])', text)
	result = ''
	for sentence in sentences:
		if result and len(result) + len(sentence) > 260:
			break
		result = (result + ' ' + sentence).strip()
	return result


def description_html(raw):
	parts = []
	if raw['description_html']:
		parts.append(raw['description_html'])
	elif raw['highlights']:
		parts.append('<ul>%s</ul>' % ''.join('<li><strong>%s</strong> %s</li>' % (html.escape(t), html.escape(d)) for t, d in raw['highlights']))
	rows = [(k, v) for k, v in raw['specs'] if not SPEC_SKIP.match(k) and v]
	if rows:
		parts.append('<h3>Specyfikacja techniczna</h3><table><tbody>%s</tbody></table>' % ''.join(
			'<tr><th>%s</th><td>%s</td></tr>' % (html.escape(k), html.escape(v)) for k, v in rows))
	return '\n'.join(parts)


def all_raw():
	for name in sorted(os.listdir(RAW), key=lambda n: int(n.split('.')[0]) if n.split('.')[0].isdigit() else 0):
		if name.endswith('.json'):
			with open(os.path.join(RAW, name), encoding='utf-8') as handle:
				yield json.load(handle)


def build():
	products, left_out, unmapped = [], [], Counter()
	seen_skus = {}
	for raw in all_raw():
		brand, label = brand_of(raw)
		if not brand:
			left_out.append((label or '(brak marki)', raw['name'], 'inna marka'))
			continue
		raw['brand_shop'] = brand
		price = raw.get('price') or ''
		try:
			price_value = float(price)
		except ValueError:
			price_value = 0
		if price_value <= 0:
			left_out.append((brand, raw['name'], 'brak ceny na cedrus.com.pl'))
			continue
		category = category_of(raw)
		if not category:
			unmapped[raw.get('category') or '(brak kategorii)'] += 1
			left_out.append((brand, raw['name'], 'kategoria bez przypisania: %s' % raw.get('category')))
			continue
		sku = raw['sku'] or 'CEDRUS-%d' % raw['id']
		if sku in seen_skus:
			left_out.append((brand, raw['name'], 'ten sam kod co %s' % seen_skus[sku]))
			continue
		seen_skus[sku] = raw['name']
		products.append({
			'name': raw['name'],
			'url': raw['url'],
			'category': category,
			'source_category': raw.get('category'),
			'price_regular': '%.2f' % price_value,
			'sku': sku,
			'brand': brand,
			'source': 'cedrus.com.pl',
			'source_id': 'cedrus-%d' % raw['id'],
			'short_description': short_description(raw),
			'description_html': description_html(raw),
			'attributes': attributes_of(raw, category),
			'images': raw['images'],
			'badges': ['NOWOŚĆ'] if 546 in (raw.get('labels') or []) else [],
		})
	products.sort(key=lambda p: (p['brand'] != 'Sunseeker', p['brand'] != 'Weibang', p['category'], p['name']))
	with open(os.path.join(OUT, 'produkty.json'), 'w', encoding='utf-8') as handle:
		json.dump(products, handle, ensure_ascii=False, indent='\t')

	lines = ['Produkty Cedrus, Weibang i Sunseeker z cedrus.com.pl', '']
	for brand in ('Cedrus', 'Weibang', 'Sunseeker'):
		lines.append('%s: %d' % (brand, sum(1 for p in products if p['brand'] == brand)))
	lines += ['Razem do importu: %d' % len(products), '', 'Kategorie sklepu:']
	for category, count in sorted(Counter(p['category'] for p in products).items()):
		brands = Counter(p['brand'] for p in products if p['category'] == category)
		lines.append('  %3d  %s  (%s)' % (count, category, ', '.join('%s %d' % b for b in sorted(brands.items()))))
	lines += ['', 'Pominięte (%d):' % len(left_out)]
	for reason, count in sorted(Counter(r[2] if not r[2].startswith('kategoria') else r[2] for r in left_out).items()):
		lines.append('  %3d  %s' % (count, reason))
	lines += ['', 'Pominięte produkty trzech marek:']
	for brand, name, reason in left_out:
		if reason != 'inna marka':
			lines.append('  %s | %s | %s' % (brand, name, reason))
	with open(os.path.join(OUT, 'PODSUMOWANIE.txt'), 'w', encoding='utf-8') as handle:
		handle.write('\n'.join(lines) + '\n')
	print('\n'.join(lines[:6 + len(set(p['category'] for p in products)) + 3]))
	if unmapped:
		print('Kategorie bez przypisania:', dict(unmapped), file=sys.stderr)


def main():
	command = sys.argv[1] if len(sys.argv) > 1 else ''
	os.makedirs(OUT, exist_ok=True)
	if command == 'fetch':
		fetch()
	elif command == 'build':
		build()
	else:
		print(__doc__)
		sys.exit(1)


if __name__ == '__main__':
	main()
