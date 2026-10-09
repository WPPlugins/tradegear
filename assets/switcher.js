/* TradeGear language switcher: open and close the list; close on an outside click or Escape.
   The switcher markup is added to the page as the last thing before </body>, after every
   footer script, so the work waits for the document to finish parsing. */
(function(){
  function init(){
    var s=document.querySelector(".sd-switch");if(!s)return;
    var l=s.querySelector(".sd-switch-list"),b=s.querySelector(".sd-switch-btn");if(!l||!b)return;
    function set(open){l.hidden=!open;b.setAttribute("aria-expanded",open?"true":"false");if(open){s.setAttribute("data-open","");}else{s.removeAttribute("data-open");}}
    b.addEventListener("click",function(){set(l.hidden);});
    document.addEventListener("click",function(e){var t=e.target;if(t&&t.closest&&!t.closest(".sd-switch"))set(false);});
    document.addEventListener("keydown",function(e){if((e.key==="Escape"||e.key==="Esc")&&!l.hidden){set(false);b.focus();}});
  }
  if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",init);}else{init();}
})();
