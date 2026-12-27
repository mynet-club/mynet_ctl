#!/bin/sh
# Run against a separate Agent and OpenWrt source snapshot. No daemon or router.
set -eu
root=$(cd "${1:?path to snapshots}" && pwd)
agent="$root/mynet_agent"
ow="$root/mynet_openwrt"
tmp=$(mktemp -d)
trap 'rm -r -- "$tmp"' EXIT
export GNB_TEST_OUT="$tmp/response.json"
export GOPROXY=off GOSUMDB=off
cat > "$tmp/contract_test.go" <<'GO'
package localapi

import (
 "net/http/httptest"
 "os"
 "strings"
 "testing"
)

func TestBetaExitContract(t *testing.T) {
 s:=NewServer(Config{ProxyConfDir:t.TempDir()})
 wireProxyStore(s)
 calls:=0
 s.Ops=func(args []string)(any,error) {
  if strings.Join(args," ")!="proxy exits --json"{t.Fatalf("unexpected operation %v",args)}
  calls++
  return map[string]any{"stdout":`{"pc":false,"summary":{"entries":[{"node_id":"11","reachable":true,"recovering":true,"active_tier":false},{"node_id":"22","reachable":true,"active_tier":true},{"node_id":"33","reachable":false,"recovering":true}]}}`},nil
 }
 for i,path:=range []string{"/api/v1/plugin/proxy","/api/v1/plugin/proxy?runtime=1"} {
  rr:=httptest.NewRecorder()
  s.mux.ServeHTTP(rr,httptest.NewRequest("GET",path,nil))
  if rr.Code!=200 || calls!=i || strings.Contains(rr.Body.String(),"exit_runtime")!=(i==1){ t.Fatalf("status=%d runtime reads=%d",rr.Code,calls) }
  if i==1 {if err:=os.WriteFile(os.Getenv("GNB_TEST_OUT"),rr.Body.Bytes(),0600);err!=nil{t.Fatal(err)}}
 }
}
GO
python3 - "$agent" "$tmp" <<'PY'
import json,sys
from pathlib import Path
agent,tmp=map(Path,sys.argv[1:])
overlay={str(agent/'mynetd/localapi/gnb_contract_test.go'):str(tmp/'contract_test.go')}
(tmp/'overlay.json').write_text(json.dumps({'Replace':overlay}))
PY
(cd "$agent" && go test -overlay "$tmp/overlay.json" -count=1 -run '^TestBetaExitContract$' ./mynetd/localapi)
node - "$ow" <<'JS'
const fs = require('node:fs'), assert = require('node:assert/strict');
const read = name => fs.readFileSync(process.argv[2] + '/' + name, 'utf8');
const endpoint = read('root/usr/share/rpcd/ucode/mynet.uc');
assert.match(endpoint, /'proxy-status':[^\n]*'\/api\/v1\/plugin\/proxy\?runtime=1'/);
const source = read('htdocs/luci-static/resources/view/mynet/proxy.js');
const body = source.slice(source.indexOf('function exitRecoveryLabel'),source.indexOf('function resolveProxySplit'));
const label = new Function('_',body + 'return exitRecoveryLabel;')(s=>s);
const {success,data} = JSON.parse(fs.readFileSync(process.env.GNB_TEST_OUT,'utf8'));
assert.equal(success,true);
assert.equal(label(data,11),'Confirming recovery');
for (const id of [22,33,44]) assert.equal(label(data,id),'');
assert.equal(label({},11),'');
assert.equal(data.exit_runtime.summary.entries[1].active_tier,true);
console.log('PASS local API -> LuCI: opt-in, recovery, legacy, unreachable, missing peer, active tier');
JS
