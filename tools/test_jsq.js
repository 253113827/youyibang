// 验证 jsq 与 esc 的转义行为：模拟「内联 onclick 传字符串」的完整链路
// 链路：用户数据 → jsq（JS 字面量转义）→ 拼进 HTML 属性 → 浏览器解码实体 → JS 引擎解析字面量
const jsq = s => String(s ?? '').replace(/\\/g, '\\\\').replace(/'/g, "\\'");
const esc = s => String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));

const names = ["O'Neil", '张\\三', "a'b\\c", '正常姓名', '带"双引号', "反斜杠\\\\两个"];
let allok = true;
for (const name of names) {
  const attr = "del(1, '" + jsq(name) + "')";
  // 浏览器解码 HTML 属性实体（属性值用双引号包裹，实体在属性内会被解码）
  const decoded = attr.replace(/&#39;/g, "'").replace(/&quot;/g, '"').replace(/&amp;/g, '&');
  // JS 引擎解析字符串字面量：取第二个实参
  const args = decoded.slice(decoded.indexOf('(') + 1, decoded.lastIndexOf(')'));
  const got = new Function('return [' + args + '];')()[1];
  const ok = got === name;
  if (!ok) allok = false;
  console.log((ok ? 'OK  ' : 'FAIL') + ' 原值=' + JSON.stringify(name) + ' 取回=' + JSON.stringify(got));
}

// 反证：只用 esc（不加 jsq）会怎样
const bad = "O'Neil";
const attrBad = "del(1, '" + esc(bad) + "')";
const decBad = attrBad.replace(/&#39;/g, "'").replace(/&quot;/g, '"').replace(/&amp;/g, '&');
console.log('\n反证（只用 esc）属性解码后: ' + decBad);
try {
  const args = decBad.slice(decBad.indexOf('(') + 1, decBad.lastIndexOf(')'));
  const got = new Function('return [' + args + '];')()[1];
  console.log('  解析结果=' + JSON.stringify(got) + '（应为 "O" 而非 "O\'Neil"，证明会断串）');
} catch (e) {
  console.log('  解析抛错：' + e.message);
}

console.log(allok ? '\n结论：jsq 链路全部还原正确' : '\n结论：存在失败');
