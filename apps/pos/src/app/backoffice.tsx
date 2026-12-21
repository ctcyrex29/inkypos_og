import { useLocalSearchParams } from 'expo-router';
import { useEffect } from 'react';
import { View } from 'react-native';
import { BackOfficeScreen } from '@/features/backoffice/BackOfficeScreen';
import { backOfficePath } from '@/features/backoffice/bridge';
import { backOfficeOrigin } from '@/services/api';
import { useCashier } from '@/services/cashier-context';
import { useSync } from '@/services/sync-context';
import { Banner } from '@/ui/components';

/** The web back office inside the app, for owners and managers. ?barcode= opens a new product for that code. */
export default function BackOffice() {
  const { barcode } = useLocalSearchParams<{ barcode?: string }>();
  const { cashier, can } = useCashier();
  const { syncNow } = useSync();
  const allowed = can('back_office');

  // Products and prices changed in the back office reach this till as soon as the manager leaves it.
  useEffect(() => {
    if (!allowed) return;
    return () => void syncNow();
  }, [allowed, syncNow]);

  if (!allowed) {
    return (
      <View style={{ padding: 24 }}>
        <Banner
          tone="warning"
          title="Manager sign-in required"
          body={cashier ? 'The back office is for owners and managers. Switch user to continue.' : 'Sign in as an owner or manager to open the back office.'}
        />
      </View>
    );
  }
  return <BackOfficeScreen origin={backOfficeOrigin()} path={backOfficePath(barcode)} />;
}
