(function(){'use strict';
var VERSION='1.0.0',ASSET_VERSION='ms039-hub-assets-1.0.1',config=window.wkssAdminHubConfig||{},root=document.querySelector('#toplevel_page_woocommerce > ul.wp-submenu');
function pageOf(link){try{return new URL(link.href,window.location.href).searchParams.get('page')||'';}catch(error){return '';}}
function directItems(){return root?Array.prototype.slice.call(root.children).filter(function(node){return node.tagName==='LI';}):[];}
function directLink(item){for(var i=0;i<item.children.length;i++){if(item.children[i].tagName==='A'){return item.children[i];}}return null;}
if(!root){return;}
if(window.wkssAdminHub){return;}
var state={version:VERSION,assetVersion:ASSET_VERSION,state:'pending',reason:'initializing',provider:'wkss-admin-hub'};
window.wkssAdminHub=state;
function setState(value,reason){state.state=value;state.reason=reason;if(root){root.setAttribute('data-wkss-admin-hub-state',value);root.setAttribute('data-wkss-admin-hub-provider','wkss-admin-hub');}}
function fallback(reason){setState('fallback',reason&&reason!=='ok'?reason:'unspecified-fallback');}
setState('pending','initializing');
window.setTimeout(function(){
	var snapshots=[],createdList=null,createdButton=null,parentItem=null,parentLink=null;
	function rollback(reason){for(var i=snapshots.length-1;i>=0;i--){var shot=snapshots[i];shot.parent.insertBefore(shot.node,shot.next&&shot.next.parentNode===shot.parent?shot.next:null);}if(createdButton&&createdButton.parentNode){createdButton.parentNode.removeChild(createdButton);}if(createdList&&createdList.parentNode){createdList.parentNode.removeChild(createdList);}if(parentItem){parentItem.classList.remove('wkss-admin-hub-parent','wkss-open');}fallback(reason);}
	try{
		if(config.contractVersion!==VERSION||config.assetVersion!==ASSET_VERSION){fallback('config-version-mismatch');return;}
		if(window.wkssAdminHub!==state){return;}
		if(window.wkssAdminHubMenuState||root.querySelector('.wkss-admin-third-level,.wkss-admin-hub-toggle,[data-wkss-hub-js]')){fallback('legacy-or-conflicting-implementation');return;}
		var items=directItems(),parents=[],children=[],seen=Object.create(null),slugs=Array.isArray(config.slugs)?config.slugs:[];
		items.forEach(function(item){var link=directLink(item);if(!link){return;}var page=pageOf(link);if(page==='wkss'){parents.push({item:item,link:link});}if(slugs.indexOf(page)!==-1&&page!=='wkss'){if(seen[page]){seen[page].duplicate=true;}else{seen[page]={item:item,link:link,duplicate:false};children.push(seen[page]);}}});
		if(parents.length!==1){fallback(parents.length?'multiple-parents':'missing-parent');return;}
		for(var slug in seen){if(Object.prototype.hasOwnProperty.call(seen,slug)&&seen[slug].duplicate){fallback('duplicate-child');return;}}
		if(!children.length){fallback('missing-children');return;}
		parentItem=parents[0].item;parentLink=parents[0].link;createdList=document.createElement('ul');createdButton=document.createElement('button');
		createdList.className='wkss-admin-third-level';createdList.id='wkss-admin-third-level';createdList.setAttribute('role','menu');createdList.setAttribute('aria-label','WKSS plugins');
		createdButton.type='button';createdButton.className='wkss-admin-hub-toggle';createdButton.setAttribute('aria-controls',createdList.id);createdButton.setAttribute('aria-expanded','false');createdButton.setAttribute('aria-label','WKSSメニューを開閉');createdButton.innerHTML='<svg aria-hidden="true" focusable="false" viewBox="0 0 16 16" width="16" height="16"><path fill="currentColor" d="M3.5 5.75 8 10.25l4.5-4.5z"></path></svg>';
		children.forEach(function(child){snapshots.push({node:child.item,parent:child.item.parentNode,next:child.item.nextSibling});});
		children.forEach(function(child){child.link.setAttribute('role','menuitem');createdList.appendChild(child.item);});
		parentItem.classList.add('wkss-admin-hub-parent');parentItem.appendChild(createdList);parentLink.insertAdjacentElement('afterend',createdButton);
		function open(value){parentItem.classList.toggle('wkss-open',value);createdButton.setAttribute('aria-expanded',value?'true':'false');}
		open(!!createdList.querySelector('.current,a[aria-current="page"]'));
		createdButton.addEventListener('click',function(){open(!parentItem.classList.contains('wkss-open'));});
		createdButton.addEventListener('keydown',function(event){var links=Array.prototype.slice.call(createdList.querySelectorAll('a'));if(event.key==='ArrowDown'||event.key==='Home'||event.key==='ArrowUp'||event.key==='End'){event.preventDefault();open(true);if(links.length){links[event.key==='ArrowUp'||event.key==='End'?links.length-1:0].focus();}}else if(event.key==='Escape'){event.preventDefault();open(false);parentLink.focus();}});
		createdList.addEventListener('keydown',function(event){var links=Array.prototype.slice.call(createdList.querySelectorAll('a')),index=links.indexOf(document.activeElement);if(event.key==='Escape'){event.preventDefault();open(false);createdButton.focus();}else if(event.key==='ArrowDown'||event.key==='ArrowUp'){event.preventDefault();if(links.length){links[(index+(event.key==='ArrowDown'?1:-1)+links.length)%links.length].focus();}}else if(event.key==='Home'||event.key==='End'){event.preventDefault();if(links.length){links[event.key==='Home'?0:links.length-1].focus();}}});
		setState('transformed','ok');
	}catch(error){rollback('exception');}
},0);
})();
