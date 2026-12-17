define([
], function () {
    'use strict';
    
    // Make sure we dont do any resumes before user done a action that sends a suspend
    var suspendActionHaveBeenTriggered = false;
    
    function suspend() {
            window.collector.checkout.api.suspend();
            suspendActionHaveBeenTriggered = true;
    };
    function resume() {
         if (suspendActionHaveBeenTriggered === true) {
            window.collector.checkout.api.resume();
            suspendActionHaveBeenTriggered = false;
         }
    };

    // Resume regardless of the guard, for an action that suspended and must reload once it is done (WAL-49)
    function forceResume() {
        window.collector.checkout.api.resume();
        suspendActionHaveBeenTriggered = false;
    };

    return {
        suspend: suspend,
        resume: resume,
        forceResume: forceResume,
    };
});