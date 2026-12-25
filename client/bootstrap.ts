import { captureActivation, captureReset, discardActivationFragment, discardResetFragment } from '@fight-systems/react-foundation/account';
import { browserThemeEnvironment, prepaintTheme } from '@fight-systems/react-foundation/controls';

const discard = () => {
  if (discardActivationFragment(window, location, history) || discardResetFragment(window, location, history)) {
    window.dispatchEvent(new Event('symfony:credential-discarded'));
  }
};
captureActivation(window, location, history);
captureReset(window, location, history);
window.addEventListener('hashchange', discard);
prepaintTheme(browserThemeEnvironment());
