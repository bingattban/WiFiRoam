const fs=require('fs'),path=require('path');
if(process.argv.length!==4) throw Error('Usage: node compare-frontend-case-bodies.cjs <baseline-frontend> <candidate-frontend>');
const p=path.resolve(process.argv[3]);
const ts=require(path.join(p,'node_modules/typescript'));
const old=path.resolve(process.argv[2], 'src/__tests__'), now=path.join(p,'src/__tests__');
function structure(n){
  const children=[];ts.forEachChild(n,c=>{children.push(structure(c));});
  return [n.kind, ...(children.length?children:[n.text!==undefined ? n.text : n.getText()])];
}
function extract(dir){
 const out=new Map();
 for(const f of fs.readdirSync(dir).filter(x=>x.endsWith('.spec.ts'))){
  const sf=ts.createSourceFile(f,fs.readFileSync(path.join(dir,f),'utf8'),ts.ScriptTarget.Latest,true);
  function visit(n){
   if(ts.isCallExpression(n)&&n.arguments.length>=2&&ts.isStringLiteralLike(n.arguments[0])&&(ts.isIdentifier(n.expression)&&['it','test'].includes(n.expression.text)||ts.isCallExpression(n.expression)&&ts.isPropertyAccessExpression(n.expression.expression)&&n.expression.expression.name.text==='each')){
    const name=n.arguments[0].text;
    const code=JSON.stringify([structure(n.expression),...n.arguments.map(structure)]);
    if(out.has(name)) throw Error('duplicate '+name);
    out.set(name,{code,file:f});
   }
   ts.forEachChild(n,visit);
  }visit(sf);
 }return out;
}
const a=extract(old),b=extract(now);
let diff=0;for(const [name,x] of a){if(!b.has(name)||b.get(name).code!==x.code){diff++;console.log(name,x.file,b.get(name)?.file);}}
console.log(JSON.stringify({old:a.size,new:b.size,changedOrMissing:diff}));
if(diff)process.exitCode=1;
