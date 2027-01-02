@extends('layouts.app')
@section('title', '下载 MyNet')
@section('description', '按系统和架构下载 MyNet Desktop、Lite 或 CLI，查看签名和 SHA-256，了解 OpenGNB 组网引擎。')
@section('content')
@php $tenantQuery = \App\Services\Release\TenantDownload::suffix(); @endphp

<div class="release">
  <section class="shelf">
    <div class="frame">
      <div class="release-top">
        <div><div class="kicker">MYNET　 /　 SOFTWARE</div>
          <h1>下载 MyNet</h1>
          <p>选择设备系统和使用方式，获取对应的安装包。</p>
        </div>
        <a href="/downloads{{ $tenantQuery }}">历史版本与独立组件 ↗</a>
      </div>
      @if($mobile)
        <p>MyNet 移动应用
          @foreach($mobile as $os => $app)
            <a href="/downloads{{ $tenantQuery ? $tenantQuery.'&' : '?' }}product=mynet#{{ $os }}">{{ $os === 'ios' ? 'iOS' : 'Android' }} {{ $app['version'] }}</a>
          @endforeach
        </p>
      @endif
      @if($latestReleases)
        <p>Linux amd64 稳定版
          @foreach($latestReleases as $key => $item)
            <a href="/downloads{{ $tenantQuery ? $tenantQuery.'&' : '?' }}product={{ $key }}">{{ $products[$key]['name'] }} {{ $item->version }}</a>
          @endforeach
        </p>
      @endif
      <div class="chooser">
        <div class="choices">
          <h2>操作系统</h2>
          <div id="platforms" class="chips">
            @foreach(['darwin'=>'macOS','windows'=>'Windows','linux'=>'Linux','openwrt'=>'OpenWrt'] as $os=>$label)
              <button type="button" data-os="{{ $os }}" aria-pressed="false">{{ $label }}</button>
            @endforeach
          </div>
          <h2>客户端版本</h2>
          <div id="editions"></div>
          <div id="target-picker" hidden><label for="target">架构与固件</label> <select id="target"></select></div>
          <a id="router-help" href="/openwrt{{ $tenantQuery }}" hidden>查询路由器兼容性 →</a>
        </div>
        <div class="result" aria-live="polite">
          <div class="kicker"><span></span> BETA　/　测试通道</div>
          <p id="message">正在读取发行清单…</p>
          <div id="package" hidden>
            <h2 id="product"></h2>
            <p id="identity"></p>
            <div id="artifacts"></div>
            <p id="notice"></p>
            <a id="manifest">发行清单 ↗</a>
          </div>
          <noscript><a href="/downloads{{ $tenantQuery }}">前往版本下载页</a></noscript>
        </div>
      </div>
    </div>
  </section>
  <div class="frame">
    <section class="utility" aria-label="安装帮助">
      <a href="/openwrt{{ $tenantQuery }}"><b>OpenWrt 兼容查询 ↗</b><p>核对固件版本与处理器架构</p></a>
      <a href="/setup"><b>配置部署 ↗</b><p>登录并获取节点配置文件</p></a>
      <a href="/tools"><b>脚本与插件 ↗</b><p>查找可用的辅助工具</p></a>
    </section>
    <section class="upstream" id="opengnb">
      <div>
        <div class="kicker">OPEN SOURCE　/　开源基础</div>
        <h2>认识 OpenGNB</h2>
        <p>MyNet 的组网引擎源自 OpenGNB。它在设备之间建立三层虚拟网络，通过索引节点发现对端，尝试 NAT 打洞和点对点直连。直连受限时，也可以使用配置好的转发节点。</p>
        <p>MyNet 在上游基础上维护自己的 GNB 构建，并提供图形界面、节点配置、服务管理和软件更新。使用 MyNet 时，请以对应发行清单中的 GNB 版本为准。</p>
        <a href="https://www.mynet.club/opengnb">了解组网原理 →</a>
      </div>
      <div class="source">
        <strong>gnbdev / opengnb</strong><p>上游项目 · GNU GPL v3</p>
        <a href="https://github.com/gnbdev/opengnb">查看源代码 ↗</a>
        <a href="https://github.com/gnbdev/opengnb/releases">上游发行版 ↗</a>
        <a href="/downloads{{ $tenantQuery ? $tenantQuery.'&' : '?' }}product=gnb">MyNet 的 GNB 构建 →</a>
      </div>
    </section>
  </div>
</div>
@endsection
@push('scripts')
<script>
(() => {
 const el = id => document.getElementById(id)
 const query = new URLSearchParams(location.search)
 const platforms = [...document.querySelectorAll('[data-os]')]
 const labels = {
   'mynet':['MyNet Desktop','独立桌面窗口，适合日常使用'],
   'mynet-lite':['MyNet Lite','用浏览器管理设备和网络'],
   'mynet-cli':['MyNet CLI','通过命令行管理服务器或路由器']
 }
 const device = navigator.platform || ''
 let os = platforms.some(b=>b.dataset.os===query.get('os')) ? query.get('os') :
    /^Win/.test(device) ? 'windows' : /^Mac/.test(device) ? 'darwin' : 'linux'
 let edition = ({desktop:'mynet',lite:'mynet-lite',agent:'mynet-cli',openwrt:'mynet-cli'})[query.get('edition')]
 let catalog, revision=0
 const node = (tag,text) => {const n=document.createElement(tag);n.textContent=text;return n}
 const url = path => {
   const u=new URL(path,location.origin)
   if(u.origin!==location.origin || !u.pathname.startsWith('/d/')) throw Error('URL')
   return u.href
 }
 const json = async path => {
   const response=await fetch(url(path),{cache:'no-store'})
   if(!response.ok) throw Error('HTTP')
   return response.json()
 }
 function message(text) {
   el('package').hidden=true
   el('message').hidden=false
   el('message').textContent=text
 }
 function file(item) {
   const card=node('div','')
   const link=node('a','↓　下载 '+item.kind.toUpperCase()+'　·　'+(item.size/1048576).toFixed(1)+' MB')
   const download = new URL(url(item.url))
   const tenant = @json(\App\Services\Release\TenantDownload::domain())
   if (tenant) download.searchParams.set('tenant', tenant)
   else link.download=item.file
   link.href=download.href;link.className='download'
   const details=node('details','')
   const signature=node('a','下载 Ed25519 签名 ↗')
   signature.href=url(item.signature_ref)
   const copy=node('button','复制摘要')
   copy.onclick=async()=>{try{await navigator.clipboard.writeText(item.sha256);copy.textContent='已复制'}catch{copy.textContent='请手动复制上方摘要'}}
   details.append(node('summary','文件名与 SHA-256 校验'),node('code',item.file),node('code',item.sha256),copy,signature)
   card.append(link,details)
   return card
 }
 async function load(entry) {
   const ticket=++revision
   message('正在读取发行清单…')
   try {
     const m=await json(entry.manifest_url)
     if(ticket!==revision)return
     if(m.edition!==edition || m.target.os!==os || m.target.arch!==entry.target.arch ||
       (m.target.sdk_series||'')!==(entry.target.sdk_series||'') ||
       (m.target.abi||'')!==(entry.target.abi||'') || m.channel!=='beta' || !m.installers.length)throw Error('target')
     if(!(Date.parse(m.expires_at)>Date.now()))return message('此版本的发行清单已过期，请查看历史版本或稍后重试。')
     el('product').textContent=labels[edition][0]
     el('identity').textContent='v'+m.release_version+'　·　'+el('target').selectedOptions[0].text
     el('artifacts').replaceChildren(...m.installers.map(file))
     el('manifest').href=url(entry.manifest_url)
     el('notice').textContent=({
       windows:'测试版安装器未使用 Authenticode 签名，Windows 可能提示未知发布者。',
       darwin:'适用于 Apple 芯片。测试版 PKG 外层未使用 Apple Installer 证书签名。',
       linux:'解压后查看 install.sh，确认安装路径再运行。仅适用于 glibc 系统。',
       openwrt:'请先核对固件系列与 opkg/apk 架构（DISTRIB_ARCH）。原生包与独立 TGZ 任选其一，避免混装。'
     })[os]
     el('message').hidden=true;el('package').hidden=false
   }catch{if(ticket===revision)message('无法加载此版本，请稍后重试或查看历史版本。')}
 }
 function targetLabel(t) {
   const archLabel = t.abi ? t.abi : (t.arch==='amd64' ? 'x86_64' : t.arch)
   return [os==='openwrt'?'OpenWrt '+t.sdk_series:'', archLabel].filter(Boolean).join(' · ')
 }
 function render() {
   platforms.forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.os===os)))
   el('router-help').hidden=os!=='openwrt'
   if(!catalog)return
   const rows=id=>(catalog[id]?.channels?.beta||[]).filter(e=>e.target.os===os)
   const available=Object.keys(labels).filter(id=>rows(id).length)
   if(!available.includes(edition))edition=available[0]
   el('editions').replaceChildren(...available.map(id=>{
     const b=node('button','')
     b.append(node('b',labels[id][0]),node('small',labels[id][1]))
     b.setAttribute('aria-pressed',String(id===edition))
     b.onclick=()=>{edition=id;render()}
     return b
   }))
   el('target-picker').hidden=true
   if(!edition){revision++;return message('此系统暂无 Beta 安装包，请查看历史版本。')}
   const targets=rows(edition).sort((a,b)=>(b.target.sdk_series||'').localeCompare(a.target.sdk_series||'')
     || (a.target.arch||'').localeCompare(b.target.arch||'')
     || (a.target.abi||'').localeCompare(b.target.abi||''))
   const picker=el('target')
   picker.replaceChildren(...targets.map(({target:t},i)=>new Option(targetLabel(t),String(i))))
   el('target-picker').hidden=targets.length<2
   picker.onchange=()=>load(targets[picker.selectedIndex])
   load(targets[0])
 }
 platforms.forEach(b=>b.onclick=()=>{os=b.dataset.os;render()})
 render()
 json('/d/v2/bundles.json').then(data=>{catalog=data.editions;render()}).catch(()=>message('无法读取发行目录，请查看历史版本或稍后重试。'))
})()
</script>
@endpush
