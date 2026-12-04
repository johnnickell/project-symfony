import { captureActivation, captureReset, discardActivationFragment, discardResetFragment } from '@fight/react/account';
import { browserThemeEnvironment, prepaintTheme } from '@fight/react/controls';

const discard = () => {
  if (discardActivationFragment(window, location, history) || discardResetFragment(window, location, history)) {
    window.dispatchEvent(new Event('symfony:credential-discarded'));
  }
};
captureActivation(window, location, history);
captureReset(window, location, history);
window.addEventListener('hashchange', discard);
prepaintTheme(browserThemeEnvironment());
