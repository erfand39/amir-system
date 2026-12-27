import os,json,socket,subprocess,tempfile,urllib.request,urllib.error,http.cookiejar,pathlib
from http_helpers import wait_for_router
root=pathlib.Path(__file__).resolve().parents[1]
php=json.loads(os.environ.get('AMIR_TEST_PHP_COMMAND','["php"]'))+['-d','display_errors=0','-d','log_errors=1']
with tempfile.TemporaryDirectory(prefix='amir-security-') as tmp:
 env=dict(os.environ,DB_DRIVER='sqlite',SQLITE_PATH=tmp+'/shop.sqlite',AMIR_ALLOW_BOOTSTRAP='true',NODE_ENV='test',COOKIE_SECURE='false',ZARINPAL_MERCHANT_ID='',SETUP_TOKEN='test-only-setup-token-very-long-7829')
 subprocess.run(php+['-r',"require 'php/core.php';$cfg=read_config();$s=new Shop(new DB($cfg),$cfg);$s->init();require 'tests/catalog-fixture.php';createFixtureProducts($s);"],cwd=root,env=env,check=True)
 with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
 origin=f'http://127.0.0.1:{port}';env['APP_URL']=origin
 log=open(tmp+'/server.log','w');proc=subprocess.Popen(php+['-S',f'127.0.0.1:{port}','php/router.php'],cwd=root,env=env,stdout=log,stderr=log)
 client=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
 count=0
 def req(path,method='GET',data=None,headers=None,status=200):
  global count
  h={} if headers is None else dict(headers)
  raw=None if data is None else (data if isinstance(data,bytes) else json.dumps(data).encode())
  if data is not None:h.setdefault('Content-Type','application/json')
  try: res=client.open(urllib.request.Request(origin+path,data=raw,method=method,headers=h))
  except urllib.error.HTTPError as e:res=e
  payload=res.read();assert res.code==status,(path,res.code,payload[:200]);count+=1
  return payload,res.headers
 try:
  wait_for_router(proc, port)
  req('/payment/sep/callback',status=405)
  req('/payment/sep/callback','POST',b'ResNum=bad',{'Content-Type':'application/x-www-form-urlencoded'},400)
  req('/payment/sep/callback','POST',b'ResNum='+b'a'*32,{'Content-Type':'application/x-www-form-urlencoded'},404)
  for path,mime in [('/assets/Vazirmatn.woff2','font/woff2'),('/images/sound-stage-720.jpg','image/jpeg'),('/offline.html','text/html'),('/404.html','text/html')]:
   data,headers=req(path)
   assert data and headers.get_content_type()==mime,(path,headers)
  for path in ['/api/bootstrap?view=1&home=1','/api/products','/api/bundles']:
   raw,h=req(path);assert not h.get('Set-Cookie');count+=1
  robots=req('/robots.txt')[0].decode().splitlines()
  assert 'Disallow: /api/' in robots and 'Allow: /api/bootstrap' not in robots
  for resource in ['bootstrap?view=1$', 'bootstrap?view=1&home=1$', 'products/', 'products?', 'reviews?product_id=', 'articles/', 'guides/']:
   assert 'Allow: /api/'+resource in robots
  assert req('/api/products')[1]['X-Robots-Tag']=='noindex'
  assert not req('/category')[1].get('X-Robots-Tag')
  req('/api/contact','POST',{}, {},419)
  raw,h=req('/api/bootstrap');csrf=json.loads(raw)['data']['csrf']
  assert h.get('Cache-Control')=='no-store' and 'object-src' in h.get('Content-Security-Policy','')
  cookie=h.get('Set-Cookie','');assert 'HttpOnly' in cookie and 'SameSite=Lax' in cookie;count+=2
  req('/api/contact','POST',{},status=419)
  req('/api/contact','POST',{}, {'X-CSRF-Token':csrf,'Origin':'https://evil.test'},403)
  req('/api/contact','POST',b'not json',{'X-CSRF-Token':csrf},400)
  req('/api/contact','POST',[],{'X-CSRF-Token':csrf},400)
  req('/api/contact','POST',b'--multipart',{'X-CSRF-Token':csrf,'Content-Type':'multipart/form-data'},415)
  req('/api/contact','POST',b'x'*262145,{'X-CSRF-Token':csrf},413)
  req('/api/contact','POST',{'phone':'09110000023','email':[]},{'X-CSRF-Token':csrf},400)
  req('/api/admin/overview',status=401)
  req('/api/products?q='+urllib.parse.quote("' OR 1=1 --"))
  req('/api/auth//login','POST',{}, {'X-CSRF-Token':csrf},400)
  req('/api/%61uth/login','POST',{}, {'X-CSRF-Token':csrf},400)
  for path in ['/.env','/php/core.php','/database/01_schema.sql','/tests/php-security.php']:req(path,status=404)
  product=json.loads(req('/api/products?limit=1')[0])['data']['items'][0]
  url='/product/'+urllib.parse.quote(product['slug'])
  assert req(url)[0]==req(url+'/')[0]
  missing,_=req('/product/no-such-product-qa/',status=404)
  import re
  for fallback in [missing,req('/offline.html')[0]]:
   css=re.search(rb'href="(/assets/style[^"]+)"',fallback).group(1).decode()
   assert req(css)[1].get('Content-Type','').startswith('text/css')
  markup=req(url)[0].decode()
  node=json.loads(re.search(r'<script type="application/ld\+json">(.+?)</script>',markup).group(1))
  assert node['@type']=='Product' and node['offers']['price']==product['price_toman']*10
  assert node['offers']['url']==origin+url and node['offers']['priceCurrency']=='IRR'
  assert '<h1>'+product['title']+'</h1>' in markup and '1,000,000 تومان' in markup
  assert 'class="boot"' not in markup
  crumbs=json.loads(re.findall(r'<script type="application/ld\+json">(.+?)</script>',markup)[1])
  assert crumbs['@type']=='BreadcrumbList' and crumbs['itemListElement'][-1]['name']==product['title']
  category=crumbs['itemListElement'][-2]['item'].removeprefix(origin)
  assert category.startswith('/category/') and 'href="'+category+'"' in req('/category')[0].decode()
  assert 'href="'+url+'"' in req(category)[0].decode()
  sitemap=req('/sitemap.xml')[0].decode()
  assert origin+category in sitemap and '/category/amps' not in sitemap
  assert b'noindex,follow' in req('/category/amps')[0] and b'noindex' not in req(category)[0]
  assert '/category/' in sitemap and origin+'/sitemap.xml' in req('/robots.txt')[0].decode()
  for guide in ['terms','privacy','delivery','returns','faq']:
   path='/'+guide
   assert origin+path in sitemap and ('rel="canonical" href="'+origin+path+'"') in req(path)[0].decode()
   assert json.loads(req('/api/guides'+path)[0])['data']['intro']
  assert b'noindex' in req('/admin')[0]
  req('/article/not-a-real-page',status=404)
  req('/category/not-a-real-page',status=404)
  page,h=req('/');assert 'frame-ancestors' in h.get('Content-Security-Policy','');count+=1
  # Failed setup attempts count toward the same durable quota.
  for i in range(5):req('/api/setup','POST',{'setup_token':'wrong'}, {'X-CSRF-Token':csrf},403)
  raw,h=req('/api/setup','POST',{'setup_token':'wrong'}, {'X-CSRF-Token':csrf},429);assert h.get('Retry-After')=='60';count+=1
  print('PHP HTTP security checks passed:',count)
 finally:proc.terminate();proc.wait(timeout=5);log.close()
