#!/usr/bin/env python3
"""Validate already-signed APKs. This program never reads or creates a private key."""
import argparse, hashlib, json, os, re, shutil, subprocess, tempfile, urllib.request
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]; WEB=ROOT/'downloads/android'; META=WEB/'release.json'
PIN=ROOT/'android/release-certificate.sha256'; PACKAGE='ru.urovia.app'; ORIGIN='https://urovia.ru'

def check(ok,msg):
    if not ok: raise SystemExit(msg)
def build_tool(name):
    sdk=os.getenv('ANDROID_HOME') or os.getenv('ANDROID_SDK_ROOT') or ''
    p=Path(sdk)/'build-tools/35.0.0'/(name+('.bat' if os.name=='nt' and name=='apksigner' else '.exe' if os.name=='nt' else ''))
    return str(p) if p.is_file() else shutil.which(name) or name

def run(tool,*args):
    return subprocess.check_output([build_tool(tool),*map(str,args)],encoding='utf-8',errors='replace')

def digest(f):
    with f.open('rb') as s: return hashlib.file_digest(s,'sha256').hexdigest()

def inspect(apk):
    check(apk.is_file() and not apk.is_symlink() and 4096<apk.stat().st_size<80*1024*1024,'Invalid APK size or path')
    check(PIN.is_file(),'Enroll the owner-controlled certificate fingerprint in android/release-certificate.sha256 before publishing')
    cert=PIN.read_text().strip().lower();check(re.fullmatch('[a-f0-9]{64}',cert),'Malformed public certificate fingerprint')
    sig=run('apksigner','verify','--verbose','--print-certs',apk)
    certs=re.findall(r'^Signer #\d+ certificate SHA-256 digest: ([0-9a-fA-F]{64})$',sig,re.M)
    check([x.lower() for x in certs]==[cert], 'APK is not signed with the enrolled UROVIA release certificate')
    check('Verified using v2 scheme (APK Signature Scheme v2): true' in sig and 'CN=Android Debug' not in sig,'Release signature is invalid')
    out=run('aapt','dump','badging',apk)
    p=re.search(r"^package: name='([^']+)' versionCode='([0-9]+)' versionName='([^']+)'",out,re.M)
    check(p and p[1]==PACKAGE and re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+',p[3]) and int(p[2])>0,'Unexpected application ID or version')
    check('application-debuggable' not in out and "launchable-activity: name='ru.urovia.app.MainActivity'" in out,'Release manifest missing required launcher or debuggable')
    perms=set(re.findall(r"^uses-permission(?:-sdk-\d+)?: name='([^']+)'",out,re.M));check(perms=={'android.permission.INTERNET','android.permission.CAMERA'},'Unexpected permissions in release APK')
    name=f'urovia-{p[3]}.apk';return {'version':p[3],'versionCode':int(p[2]),'package':PACKAGE,'url':'/downloads/android/'+name,'bytes':apk.stat().st_size,'sha256':digest(apk)}

def verify():
    saved=json.loads(META.read_text());name=saved.get('url','');check(isinstance(name,str) and re.fullmatch(r'/downloads/android/urovia-\d+\.\d+\.\d+\.apk',name),'Invalid local release URL'); apk=WEB/Path(name).name
    check(inspect(apk)==saved,'Metadata does not match signed APK');print('Signed release verified:',saved['version'],saved['sha256']);return saved

def stage(apk):
    meta=inspect(apk);WEB.mkdir(parents=True,exist_ok=True);target=WEB/Path(meta['url']).name
    if META.exists():
        old=verify();check(old==meta or meta['versionCode']>old['versionCode'],'Version code must increase on each update')
    if target.exists(): check(digest(target)==meta['sha256'],'Do not replace an immutable release URL')
    elif apk.resolve()!=target.resolve(): shutil.copyfile(apk,target)
    tmp=META.with_suffix('.tmp');tmp.write_text(json.dumps(meta,ensure_ascii=False,indent=2)+'\n');tmp.replace(META);verify()

def live():
    meta=verify()
    import time
    with urllib.request.urlopen(ORIGIN+'/downloads/android/release.json?verify='+str(int(time.time())),timeout=30) as resp:
        check(resp.status==200 and resp.geturl().startswith(ORIGIN+'/downloads/android/release.json?') and json.load(resp)==meta,'Live release metadata differs')
    with urllib.request.urlopen(ORIGIN+meta['url'],timeout=60) as resp:
        check(resp.status==200 and resp.geturl()==ORIGIN+meta['url'] and resp.headers.get_content_type()=='application/vnd.android.package-archive','APK URL or MIME mismatch')
        h=hashlib.sha256();n=0
        while buf:=resp.read(65536):
            n+=len(buf);check(n<=meta['bytes'],'Excess bytes');h.update(buf)
        check(n==meta['bytes'] and h.hexdigest()==meta['sha256'],'Live APK bytes differ')
    print('Official HTTPS download, MIME, bytes and SHA-256 verified')
if __name__=='__main__':
    cli=argparse.ArgumentParser();sub=cli.add_subparsers(dest='command',required=True);sub.add_parser('verify');sub.add_parser('live');sub.add_parser('stage').add_argument('apk',type=Path);args=cli.parse_args()
    if args.command=='stage':stage(args.apk)
    elif args.command=='live':live()
    else:verify()
